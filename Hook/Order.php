<?php
declare(strict_types=1);

namespace App\Plugin\EduCredits\Hook;

use App\Consts\Hook as HookPoint;
use App\Model\Commodity;
use App\Model\Order as OrderModel;
use App\Util\Plugin as PluginUtil;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Kernel\Annotation\Hook;
use Kernel\Consts\Base;
use Kernel\Exception\JSONException;
use Kernel\Plugin\Entity\Stock;
use Kernel\Util\Context;

final class Order
{
    private const PLUGIN_NAME = 'EduCredits';
    private const FIELD_NAME = 'edu_credit_user_id';
    private const CREDIT_ID_PATTERN = '/^uid_[a-f0-9]{24}$/';
    private const ENDPOINT_PATH = '/api/admin-key/credits/add';
    private const MAX_AMOUNT = 1000000;
    private const MAX_RESPONSE_BYTES = 1048576;
    private static ?string $pendingCreditId = null;

    /**
     * Add the buyer-facing field to the normal ACG-Faka commodity form.
     */
    #[Hook(point: HookPoint::USER_API_INDEX_COMMODITY_DETAIL_INFO)]
    public function addCreditIdWidget(array &$item): void
    {
        if (!$this->isTargetCommodity($item['id'] ?? null)) {
            return;
        }
        if ($this->shareLink((string)($_GET['edu_share'] ?? ''), (int)($item['id'] ?? 0))) {
            return;
        }

        $widgets = $item['widget'] ?? [];
        if (is_string($widgets)) {
            $widgets = json_decode($widgets, true) ?: [];
        }
        if (!is_array($widgets)) {
            $widgets = [];
        }

        foreach ($widgets as $widget) {
            if (is_array($widget) && ($widget['name'] ?? '') === self::FIELD_NAME) {
                $item['widget'] = $widgets;
                return;
            }
        }

        $widgets[] = [
            'name' => self::FIELD_NAME,
            'cn' => '额度 ID',
            'type' => 'text',
            'placeholder' => '请输入完整额度 ID，例如 uid_...',
            'regex' => '^uid_[a-f0-9]{24}$',
            'error' => '额度 ID 格式不正确',
        ];
        $item['widget'] = $widgets;
    }

    #[Hook(point: HookPoint::USER_API_INDEX_COMMODITY_LIST)]
    public function virtualListStock(array &$items): void
    {
        foreach ($items as &$item) {
            if ($this->isTargetCommodity($item['id'] ?? null)) {
                $item['stock'] = self::MAX_AMOUNT;
                $item['stock_state'] = 4;
            }
        }
        unset($item);
    }

    /**
     * Treat configured recharge goods as virtual goods so they do not run out
     * of local manual-delivery stock.
     */
    #[Hook(point: HookPoint::SERVICE_SHOP_GET_ITEM_STOCK)]
    public function virtualStock(Commodity $commodity, ?string $race, ?array $sku): ?Stock
    {
        if (!$this->isTargetCommodity($commodity->id)) {
            return null;
        }

        return new Stock(self::MAX_AMOUNT);
    }

    /**
     * Validate the field before ACG-Faka creates an order.
     */
    #[Hook(point: HookPoint::USER_API_ORDER_TRADE_BEGIN)]
    public function validateTrade(array &$map): void
    {
        $share = $this->shareLink(
            trim((string)($map['edu_share_token'] ?? '')),
            (int)($map['item_id'] ?? 0)
        );
        if ($share) {
            $map[self::FIELD_NAME] = $share['credit_id'];
        }
        if (!$this->isTargetCommodity($map['item_id'] ?? null)) {
            return;
        }

        $this->validateSettings();

        $commodity = Commodity::query()->find((int)$map['item_id'], ['id', 'delivery_way', 'contact_type']);
        if (!$commodity || (int)$commodity->delivery_way === 0) {
            throw new JSONException('自动充值商品必须设置为手动发货模式');
        }
        if ((int)$commodity->contact_type !== 0) {
            throw new JSONException('自动充值商品的联系方式类型必须设置为“任意”');
        }

        $userId = trim((string)($map[self::FIELD_NAME] ?? ''));
        if (!preg_match(self::CREDIT_ID_PATTERN, $userId)) {
            throw new JSONException('请输入正确的额度 ID');
        }

        self::$pendingCreditId = $userId;
        $map['contact'] = $userId;

        $amount = $this->positiveInteger($map['num'] ?? null);
        if ($amount < 1 || $amount > self::MAX_AMOUNT) {
            throw new JSONException('购买数量必须在 1 到 1000000 之间');
        }
    }

    /**
     * Logged-in purchases replace contact with a random value while building
     * the order. Restore and persist the validated credit ID before saving.
     */
    #[Hook(point: HookPoint::USER_API_ORDER_TRADE_PAY_BEGIN)]
    public function persistCreditId(Commodity $commodity, OrderModel $order, mixed $pay): void
    {
        if (!$this->isTargetCommodity($commodity->id)) {
            return;
        }

        $userId = trim((string)self::$pendingCreditId);
        if (!preg_match(self::CREDIT_ID_PATTERN, $userId)) {
            $this->writeLog("order={$order->trade_no} credit ID was not available while creating order");
            throw new JSONException('额度 ID 保存失败，请重新提交订单');
        }

        $widgets = json_decode((string)$order->widget, true);
        if (!is_array($widgets)) {
            $widgets = [];
        }
        $widgets[self::FIELD_NAME] = [
            'value' => $userId,
            'cn' => '额度 ID',
        ];

        $order->contact = $userId;
        $order->widget = json_encode($widgets, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Charge the remote credit account after ACG-Faka marks the order paid.
     * The remote API's idempotency key makes callback retries safe.
     */
    #[Hook(point: HookPoint::USER_API_ORDER_PAY_AFTER)]
    public function addCredits(Commodity $commodity, OrderModel $order, mixed $pay): void
    {
        if (!$this->isTargetCommodity($commodity->id)) {
            return;
        }

        $this->validateSettings();

        $userId = $this->creditIdFromOrder($order);
        if (!preg_match(self::CREDIT_ID_PATTERN, $userId)) {
            $this->writeLog("order={$order->trade_no} missing or invalid credit ID");
            throw new JSONException('订单中的额度 ID 无效，暂时无法完成充值');
        }

        $amount = (int)$order->card_num;
        if ($amount < 1 || $amount > self::MAX_AMOUNT) {
            $this->writeLog("order={$order->trade_no} invalid amount={$amount}");
            throw new JSONException('订单购买数量超出额度 API 限制');
        }

        $resultData = $this->requestAdd($userId, $amount, (string)$order->trade_no);
        $order->secret = $this->deliveryMessage($userId, $amount, (string)$order->trade_no, $resultData);
        $order->delivery_status = 1;
        $order->save();
    }

    #[Hook(point: HookPoint::USER_API_INDEX_QUERY_LIST)]
    public function annotateQueryOrders(array &$data): void
    {
        $this->annotateQueryData($data, $this->commodityIds());
    }

    #[Hook(point: HookPoint::RENDER_VIEW)]
    public function addQueryAutoRefresh(string &$html): void
    {
        if (strtolower((string)Context::get(Base::ROUTE)) !== '/user/index/query'
            || str_contains($html, '/app/Plugin/EduCredits/Assets/User/query-refresh.js')) {
            return;
        }

        $script = ready('/app/Plugin/EduCredits/Assets/User/query-refresh.js?v=1.1.1');
        $html = preg_replace('~</body>~i', $script . '</body>', $html, 1) ?? $html;
    }

    private function annotateQueryData(array &$data, array $commodityIds): void
    {
        if (!is_array($data['list'] ?? null)) {
            return;
        }

        foreach ($data['list'] as &$item) {
            if (!is_array($item) || !in_array((int)($item['commodity_id'] ?? 0), $commodityIds, true)) {
                continue;
            }

            $item['edu_credit_auto_delivery'] = 1;
            $item['edu_credit_pending'] = (int)($item['status'] ?? 0) === 1
                && (int)($item['delivery_status'] ?? 0) === 0 ? 1 : 0;
        }
        unset($item);
    }

    private function creditIdFromOrder(OrderModel $order): string
    {
        $widgets = json_decode((string)$order->widget, true);
        $widgetValue = is_array($widgets)
            ? ($widgets[self::FIELD_NAME]['value'] ?? '')
            : '';

        return trim((string)($widgetValue ?: $order->contact));
    }

    private function requestAdd(string $userId, int $amount, string $tradeNo): array
    {
        $config = $this->config();
        $timeout = max(3.0, min(60.0, (float)($config['timeout'] ?? 15)));
        $idempotencyKey = $this->idempotencyKey($tradeNo);

        $client = new Client([
            'connect_timeout' => min(5.0, $timeout),
            'timeout' => $timeout,
            'http_errors' => false,
            'verify' => true,
        ]);

        try {
            $response = $client->post($this->endpointUrl(), [
                'headers' => [
                    'Accept' => 'application/json',
                    'Authorization' => 'Bearer ' . trim((string)$config['admin_key']),
                    'Idempotency-Key' => $idempotencyKey,
                    'User-Agent' => 'ACG-Faka-EduCredits/1.1.1',
                ],
                'json' => [
                    'user_id' => $userId,
                    'amount' => $amount,
                ],
            ]);
        } catch (GuzzleException $exception) {
            $this->writeLog("order={$tradeNo} request failed: " . $this->safeMessage($exception->getMessage()));
            throw new JSONException('额度充值接口连接失败，请稍后重试');
        }

        $status = $response->getStatusCode();
        $body = (string)$response->getBody();
        if (strlen($body) > self::MAX_RESPONSE_BYTES) {
            $this->writeLog("order={$tradeNo} response too large");
            throw new JSONException('额度充值接口返回内容过大');
        }

        try {
            $result = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $this->writeLog("order={$tradeNo} invalid JSON response, HTTP {$status}");
            throw new JSONException('额度充值接口返回格式错误');
        }
        if (!is_array($result)) {
            $this->writeLog("order={$tradeNo} response JSON is not an object");
            throw new JSONException('额度充值接口返回格式错误');
        }

        $code = $result['code'] ?? null;
        $successCodes = ['0', '200', 'ok', 'success'];
        $success = $status >= 200 && $status < 300
            && ((is_int($code) && $code < 400) || in_array(strtolower((string)$code), $successCodes, true));

        if (!$success) {
            $message = $this->safeMessage((string)($result['message'] ?? 'remote API rejected the request'));
            $this->writeLog("order={$tradeNo} rejected, HTTP {$status}, code=" . (string)$code . ", message={$message}");
            throw new JSONException('额度充值失败：' . $message);
        }

        $data = is_array($result['data'] ?? null) ? $result['data'] : [];
        $remaining = $this->responseNumber($data, [
            ['after_credits'],
            ['credits_after'],
            ['after', 'credits'],
            ['after'],
            ['remaining_credits'],
            ['current_credits'],
            ['credits'],
            ['balance'],
            ['user', 'credits'],
        ]);
        $this->writeLog("order={$tradeNo} credited user={$userId}, amount={$amount}, remaining=" . ($remaining ?? 'unknown') . ", replay=" . (!empty($data['idempotent_replay']) ? '1' : '0'));

        return $data;
    }

    private function deliveryMessage(string $userId, int $amount, string $tradeNo, array $data): string
    {
        $before = $this->responseNumber($data, [
            ['before_credits'],
            ['credits_before'],
            ['before', 'credits'],
            ['before'],
            ['previous_credits'],
            ['old_credits'],
        ]);
        $after = $this->responseNumber($data, [
            ['after_credits'],
            ['credits_after'],
            ['after', 'credits'],
            ['after'],
            ['remaining_credits'],
            ['current_credits'],
            ['credits'],
            ['balance'],
            ['user', 'credits'],
        ]);

        if ($after === null && $before !== null && is_numeric($before)) {
            $after = (string)((int)$before + $amount);
        }

        $lines = [
            '额度自动充值成功',
            '额度 ID：' . $userId,
            '本次充值：+' . $amount,
        ];
        if ($before !== null) {
            $lines[] = '充值前额度：' . $before;
        }
        $lines[] = '充值后剩余额度：' . ($after ?? '请前往额度系统查询');
        $lines[] = '订单号：' . $tradeNo;

        return implode("\n", $lines);
    }

    private function responseNumber(array $data, array $paths): ?string
    {
        foreach ($paths as $path) {
            $value = $data;
            foreach ($path as $key) {
                if (!is_array($value) || !array_key_exists($key, $value)) {
                    continue 2;
                }
                $value = $value[$key];
            }

            if ((is_int($value) || is_float($value) || is_string($value)) && is_numeric($value)) {
                return (string)$value;
            }
        }

        return null;
    }

    private function validateSettings(): void
    {
        $config = $this->config();
        if (trim((string)($config['admin_key'] ?? '')) === '') {
            throw new JSONException('自动充值插件尚未配置管理员 Key');
        }
        $this->endpointUrl();
    }

    private function endpointUrl(): string
    {
        $url = rtrim(trim((string)($this->config()['api_url'] ?? '')), '/');
        if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw new JSONException('自动充值插件 API 地址配置无效');
        }

        $parts = parse_url($url);
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true) || empty($parts['host'])) {
            throw new JSONException('API 地址必须使用 HTTP 或 HTTPS');
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new JSONException('API 地址不能包含账号、查询参数或锚点');
        }

        $path = (string)($parts['path'] ?? '');
        return str_ends_with($path, self::ENDPOINT_PATH) ? $url : $url . self::ENDPOINT_PATH;
    }

    private function config(): array
    {
        return PluginUtil::getConfig(self::PLUGIN_NAME, false);
    }

    private function commodityIds(): array
    {
        $raw = trim((string)($this->config()['commodity_ids'] ?? ''));
        if ($raw === '') {
            return [];
        }

        $ids = [];
        foreach (preg_split('/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $id) {
            if (ctype_digit($id) && (int)$id > 0) {
                $ids[] = (int)$id;
            }
        }
        return array_values(array_unique($ids));
    }

    private function isTargetCommodity(mixed $commodityId): bool
    {
        if (!is_int($commodityId) && !is_string($commodityId) && !is_float($commodityId)) {
            return false;
        }
        return in_array((int)$commodityId, $this->commodityIds(), true);
    }

    private function shareLink(string $token, int $commodityId): ?array
    {
        if ($token === '' || $commodityId < 1 || !class_exists(\App\Plugin\EduCreditLinks\Service\LinkStore::class)) {
            return null;
        }
        return \App\Plugin\EduCreditLinks\Service\LinkStore::findActive($token, $commodityId);
    }

    private function positiveInteger(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (!is_string($value) || !preg_match('/^\d+$/', $value)) {
            return 0;
        }
        return (int)$value;
    }

    private function idempotencyKey(string $tradeNo): string
    {
        $key = 'order-' . preg_replace('/[^A-Za-z0-9._~-]/', '', $tradeNo);
        if (strlen($key) < 8 || strlen($key) > 128) {
            $key = 'order-' . hash('sha256', $tradeNo);
        }
        return substr($key, 0, 128);
    }

    private function safeMessage(string $message): string
    {
        $message = trim((string)preg_replace('/\s+/', ' ', strip_tags($message)));
        if ($message === '') {
            return '未知错误';
        }
        return function_exists('mb_strcut') ? mb_strcut($message, 0, 240, 'UTF-8') : substr($message, 0, 240);
    }

    private function writeLog(string $message): void
    {
        PluginUtil::log(self::PLUGIN_NAME, $message);
    }
}
