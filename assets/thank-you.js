(() => {
    for (const section of document.querySelectorAll('[data-ove-endpoint]')) {
        const message = section.querySelector('[data-ove-message]');
        const wallet = section.querySelector('[data-ove-wallet]');
        let attempts = 0;

        async function checkReward() {
            attempts += 1;
            try {
                const response = await fetch(section.dataset.oveEndpoint, {
                    method: 'POST',
                    credentials: 'same-origin',
                    body: new URLSearchParams({
                        action: 'ove_wc_purchase_result',
                        order_id: section.dataset.oveOrder,
                        proof: section.dataset.oveProof,
                    }),
                });
                if ([403, 404].includes(response.status)) return;

                const result = await response.json();
                if (result.success) {
                    message.textContent = result.data.message;
                    if (result.data.wallet_url) {
                        wallet.href = result.data.wallet_url;
                        wallet.hidden = false;
                        wallet.style.removeProperty('display');
                        return;
                    }
                    if (result.data.status === 'failed') return;
                }
            } catch {
                // A later poll can recover from a temporary connection failure.
            }
            if (attempts < 18) window.setTimeout(checkReward, 3500);
        }

        window.setTimeout(checkReward, 800);
    }
})();
