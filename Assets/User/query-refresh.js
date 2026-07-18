!function () {
    const tradeNo = new URLSearchParams(window.location.search).get('tradeNo') || '';
    const maxAttempts = 10;
    let attempts = 0;
    let timer = null;
    let finished = false;

    if (!/^\d{18}$/.test(tradeNo)) {
        return;
    }

    function schedule() {
        if (finished || attempts >= maxAttempts) {
            return;
        }
        clearTimeout(timer);
        timer = setTimeout(check, 1500);
    }

    function refreshOrderView() {
        finished = true;
        const form = document.querySelector('.order-query-form');
        if (form) {
            form.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}));
        }
    }

    function check() {
        if (finished) {
            return;
        }
        attempts++;
        if (document.visibilityState === 'hidden') {
            schedule();
            return;
        }

        util.post({
            url: '/user/api/index/query',
            data: {keywords: tradeNo, page: 1, limit: 10},
            loader: false,
            done: response => {
                const orders = response?.data?.list || [];
                const order = orders.find(item => String(item.trade_no) === tradeNo);
                if (!order || Number(order.edu_credit_auto_delivery) !== 1) {
                    finished = true;
                    return;
                }
                if (Number(order.delivery_status) === 1) {
                    refreshOrderView();
                    return;
                }
                if (Number(order.edu_credit_pending) === 1) {
                    schedule();
                    return;
                }
                finished = true;
            },
            error: schedule,
            fail: schedule
        });
    }

    timer = setTimeout(check, 1000);
    window.addEventListener('pagehide', () => clearTimeout(timer), {once: true});
}();
