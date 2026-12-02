(() => {
    const products = window.kasirConfig.products;
    const searchInput = document.getElementById('searchProduct');
    const results = document.getElementById('productResults');
    const cartBody = document.getElementById('cartBody');
    const paymentInput = document.getElementById('payment');
    const statusMessage = document.getElementById('kasirStatus');
    const productById = new Map(products.map((product) => [Number(product.id), product]));
    let cart = [];
    let currentOrderId = null;
    let paymentMethod = 'Tunai';
    let activeSnapToken = null;
    let activeMidtransStatusUrl = null;
    let midtransStatusCheck = null;

    const rupiah = (value) => new Intl.NumberFormat('id-ID', {
        style: 'currency',
        currency: 'IDR',
        maximumFractionDigits: 0,
    }).format(Math.round(value || 0));

    const numericValue = (id) => Math.max(0, Number(document.getElementById(id).value) || 0);

    function showMessage(message, isError = false) {
        statusMessage.textContent = message;
        statusMessage.classList.toggle('is-error', isError);
    }

    function totals() {
        const quantity = cart.reduce((sum, item) => sum + item.quantity, 0);
        const subtotal = cart.reduce((sum, item) => sum + item.product.price * item.quantity, 0);
        const discountPercent = Math.min(100, numericValue('discountPercent'));
        const discountAmount = numericValue('discountAmount');
        const tax = numericValue('tax');
        const otherFee = numericValue('otherFee');
        const grandTotal = Math.max(0, subtotal - Math.round(subtotal * discountPercent / 100) - discountAmount + tax + otherFee);

        return { quantity, subtotal, grandTotal };
    }

    function updateSummary() {
        const { quantity, subtotal, grandTotal } = totals();
        document.getElementById('totalQty').textContent = quantity;
        document.getElementById('itemCount').textContent = `${quantity} Item`;
        document.getElementById('subtotal').textContent = rupiah(subtotal);
        document.getElementById('grandTotal').textContent = rupiah(grandTotal);

        const payment = numericValue('payment');
        const difference = payment - grandTotal;
        const changeBox = document.getElementById('changeBox');
        const enough = difference >= 0;
        changeBox.classList.toggle('short-payment', !enough);
        document.getElementById('changeLabel').textContent = enough ? 'KEMBALIAN' : 'UANG KURANG';
        document.getElementById('change').textContent = rupiah(Math.abs(difference));
    }

    function renderCart() {
        cartBody.replaceChildren();

        if (cart.length === 0) {
            const row = document.createElement('tr');
            const cell = document.createElement('td');
            cell.colSpan = 6;
            cell.className = 'empty-cart';
            cell.textContent = 'Keranjang masih kosong. Silakan cari atau scan barang.';
            row.append(cell);
            cartBody.append(row);
            updateSummary();
            return;
        }

        cart.forEach(({ product, quantity }, index) => {
            const row = document.createElement('tr');
            const numberCell = document.createElement('td');
            numberCell.textContent = index + 1;

            const nameCell = document.createElement('td');
            const name = document.createElement('strong');
            name.textContent = product.name;
            const code = document.createElement('small');
            code.className = 'product-code';
            code.textContent = product.code;
            nameCell.append(name, code);

            const priceCell = document.createElement('td');
            priceCell.textContent = rupiah(product.price);

            const quantityCell = document.createElement('td');
            quantityCell.className = 'text-center';
            const controls = document.createElement('div');
            controls.className = 'qty-control';
            const decrease = document.createElement('button');
            decrease.type = 'button';
            decrease.dataset.action = 'decrease';
            decrease.dataset.id = product.id;
            decrease.setAttribute('aria-label', `Kurangi ${product.name}`);
            decrease.textContent = '-';
            const quantityInput = document.createElement('input');
            quantityInput.type = 'number';
            quantityInput.min = '1';
            quantityInput.value = quantity;
            quantityInput.dataset.quantityId = product.id;
            quantityInput.setAttribute('aria-label', `Jumlah ${product.name}`);
            const increase = document.createElement('button');
            increase.type = 'button';
            increase.dataset.action = 'increase';
            increase.dataset.id = product.id;
            increase.setAttribute('aria-label', `Tambah ${product.name}`);
            increase.textContent = '+';
            controls.append(decrease, quantityInput, increase);
            quantityCell.append(controls);

            const subtotalCell = document.createElement('td');
            subtotalCell.className = 'text-right';
            subtotalCell.textContent = rupiah(product.price * quantity);

            const removeCell = document.createElement('td');
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'remove-btn';
            remove.dataset.action = 'remove';
            remove.dataset.id = product.id;
            remove.setAttribute('aria-label', `Hapus ${product.name}`);
            remove.textContent = '×';
            removeCell.append(remove);

            row.append(numberCell, nameCell, priceCell, quantityCell, subtotalCell, removeCell);
            cartBody.append(row);
        });

        updateSummary();
    }

    function addToCart(product) {
        if (activeSnapToken) {
            showMessage('Selesaikan atau batalkan sesi Midtrans yang sedang aktif sebelum mengubah keranjang.', true);
            return;
        }

        if (!product || product.stock < 1) {
            showMessage('Stok barang tidak tersedia.', true);
            return;
        }

        const item = cart.find((entry) => Number(entry.product.id) === Number(product.id));
        if (item && item.quantity >= product.stock) {
            showMessage(`Stok ${product.name} hanya ${product.stock}.`, true);
            return;
        }

        if (item) {
            item.quantity += 1;
        } else {
            cart.push({ product, quantity: 1 });
        }

        searchInput.value = '';
        results.hidden = true;
        showMessage(`${product.name} ditambahkan ke keranjang.`);
        renderCart();
        searchInput.focus();
    }

    function searchProducts() {
        const keyword = searchInput.value.trim().toLocaleLowerCase('id');
        results.replaceChildren();
        if (!keyword) {
            results.hidden = true;
            return [];
        }

        const matches = products.filter((product) =>
            [product.name, product.code, product.barcode || '']
                .some((value) => value.toLocaleLowerCase('id').includes(keyword))
        );

        if (matches.length === 0) {
            const empty = document.createElement('div');
            empty.className = 'product-item no-results';
            empty.textContent = 'Barang tidak ditemukan.';
            results.append(empty);
        } else {
            matches.slice(0, 8).forEach((product) => {
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'product-item';
                button.disabled = product.stock < 1;
                const detail = document.createElement('span');
                detail.className = 'product-result-detail';
                const name = document.createElement('strong');
                name.textContent = product.name;
                const code = document.createElement('small');
                code.textContent = `${product.code}${product.barcode ? ` · ${product.barcode}` : ''} · stok ${product.stock}`;
                detail.append(name, code);
                const price = document.createElement('strong');
                price.textContent = product.stock > 0 ? rupiah(product.price) : 'Stok habis';
                button.append(detail, price);
                button.addEventListener('click', () => addToCart(product));
                results.append(button);
            });
        }

        results.hidden = false;
        return matches;
    }

    function setPaymentMethod(method) {
        paymentMethod = method;
        document.querySelectorAll('[data-payment-method]').forEach((button) => {
            const active = button.dataset.paymentMethod === method;
            button.classList.toggle('active', active);
            button.setAttribute('aria-pressed', String(active));
        });
    }

    async function saveTransaction(status) {
        if (activeSnapToken) {
            showMessage('Order sedang menunggu Midtrans. Selesaikan pembayaran atau tunggu konfirmasi webhook.', true);
            return;
        }

        if (cart.length === 0) {
            showMessage('Keranjang masih kosong.', true);
            return;
        }

        const receiptWindow = status === 'completed' ? window.open('about:blank', '_blank') : null;
        const payload = {
            status,
            items: cart.map(({ product, quantity }) => ({ product_id: product.id, quantity })),
            payment_amount: Math.round(numericValue('payment')),
            discount_percent: numericValue('discountPercent'),
            discount_amount: Math.round(numericValue('discountAmount')),
            tax: Math.round(numericValue('tax')),
            other_fee: Math.round(numericValue('otherFee')),
            payment_method: paymentMethod,
            customer_type: document.getElementById('customerType').value,
            customer_contact: document.getElementById('customerContact').value.trim(),
        };
        if (currentOrderId) payload.order_id = currentOrderId;

        try {
            const response = await fetch(window.kasirConfig.storeUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                },
                body: JSON.stringify(payload),
            });
            const data = await response.json();

            if (!response.ok) {
                receiptWindow?.close();
                const firstError = Object.values(data.errors || {}).flat()[0];
                throw new Error(firstError || data.message || 'Transaksi gagal disimpan.');
            }

            if (status === 'held') {
                showMessage(`${data.order_number} berhasil ditahan.`);
                window.location.reload();
                return;
            }

            if (data.receipt_driver === 'pdf' && data.receipt_url && receiptWindow) {
                receiptWindow.location = data.receipt_url;
            } else {
                receiptWindow?.close();
            }

            cart = [];
            currentOrderId = null;
            paymentInput.value = '';
            renderCart();

            const retryButton = document.getElementById('receiptRetry');
            if (data.receipt_printed) {
                retryButton.hidden = true;
                showMessage(`Pembayaran ${data.order_number} berhasil. ${data.receipt_message}`);
                window.setTimeout(() => window.location.reload(), 1500);
            } else {
                retryButton.dataset.url = data.receipt_retry_url;
                retryButton.hidden = false;
                showMessage(`Pembayaran ${data.order_number} tersimpan, tetapi cetak struk gagal.`, true);
            }
        } catch (error) {
            receiptWindow?.close();
            showMessage(error.message, true);
        }
    }

    function checkMidtransStatus(statusUrl) {
        if (midtransStatusCheck) return midtransStatusCheck;

        midtransStatusCheck = (async () => {
            for (let attempt = 0; attempt < 30; attempt += 1) {
                try {
                    const response = await fetch(statusUrl, {
                        headers: { 'Accept': 'application/json' },
                    });
                    const data = await response.json();
                    if (!response.ok) throw new Error(data.message || 'Status pembayaran tidak dapat diperiksa.');

                    if (data.status === 'completed') {
                        activeSnapToken = null;
                        activeMidtransStatusUrl = null;
                        setMidtransLocked(false);
                        const midtransButton = document.getElementById('midtransButton');
                        midtransButton.disabled = false;
                        midtransButton.textContent = 'BAYAR VIA MIDTRANS';
                        cart = [];
                        currentOrderId = null;
                        paymentInput.value = '';
                        document.getElementById('discountPercent').value = 0;
                        document.getElementById('discountAmount').value = 0;
                        document.getElementById('tax').value = 0;
                        document.getElementById('otherFee').value = 0;
                        document.getElementById('customerType').value = 'Umum';
                        document.getElementById('customerContact').value = '';
                        searchInput.value = '';
                        results.hidden = true;
                        setPaymentMethod('Tunai');
                        document.getElementById('midtransReceiptLink').href = data.receipt_url;
                        document.getElementById('midtransReceiptLink').hidden = false;
                        document.getElementById('transactionNumber').textContent = data.order_number;
                        showMessage(`Pembayaran ${data.order_number} terkonfirmasi. Struk sudah dibuat oleh server.`);
                        renderCart();
                        return;
                    }

                    if (data.status === 'cancelled') {
                        activeSnapToken = null;
                        activeMidtransStatusUrl = null;
                        document.getElementById('midtransButton').disabled = false;
                        document.getElementById('midtransButton').textContent = 'BAYAR VIA MIDTRANS';
                        showMessage(`Pembayaran ${data.order_number} gagal atau kedaluwarsa. Stok sudah dikembalikan.`, true);
                        window.setTimeout(() => window.location.reload(), 1200);
                        return;
                    }
                } catch (error) {
                    showMessage(error.message, true);
                    return;
                }

                await new Promise((resolve) => window.setTimeout(resolve, 2000));
            }

            showMessage('Pembayaran masih menunggu konfirmasi Midtrans. Klik tombol Midtrans untuk membuka sesi yang sama.');
        })().finally(() => {
            midtransStatusCheck = null;
        });

        return midtransStatusCheck;
    }

    function openSnapPayment() {
        if (!window.snap || !activeSnapToken || !activeMidtransStatusUrl) {
            showMessage('Snap Midtrans belum siap. Periksa Client Key Sandbox dan muat ulang halaman.', true);
            return;
        }

        window.snap.pay(activeSnapToken, {
            onSuccess: () => {
                showMessage('Pembayaran diterima Snap. Menunggu konfirmasi webhook dari Midtrans.');
                checkMidtransStatus(activeMidtransStatusUrl);
            },
            onPending: () => {
                showMessage('Pembayaran menunggu penyelesaian. Status akan dikonfirmasi oleh webhook.');
                checkMidtransStatus(activeMidtransStatusUrl);
            },
            onError: () => {
                showMessage('Pembayaran belum berhasil. Menunggu status final dari Midtrans.', true);
                checkMidtransStatus(activeMidtransStatusUrl);
            },
            onClose: () => {
                showMessage('Jendela pembayaran ditutup. Sesi yang sama bisa dibuka kembali.');
            },
        });
    }

    function setMidtransLocked(locked) {
        [
            'searchProduct', 'searchButton', 'customerType', 'customerContact',
            'discountPercent', 'discountAmount', 'tax', 'otherFee', 'payment',
            'holdButton', 'cancelButton', 'payButton',
        ].forEach((id) => {
            document.getElementById(id).disabled = locked;
        });
        document.querySelectorAll('#cartBody button, #cartBody input, .payment-method button, [data-quick-amount]')
            .forEach((element) => { element.disabled = locked; });
        document.getElementById('midtransButton').disabled = false;
    }

    async function startMidtransCheckout() {
        if (cart.length === 0) {
            showMessage('Keranjang masih kosong.', true);
            return;
        }

        if (!window.kasirConfig.midtransConfigured || !window.snap) {
            showMessage('Midtrans belum siap. Isi Server Key dan Client Key Sandbox, lalu muat ulang halaman.', true);
            return;
        }

        if (activeSnapToken) {
            openSnapPayment();
            return;
        }

        const button = document.getElementById('midtransButton');
        button.disabled = true;
        try {
            const response = await fetch(window.kasirConfig.midtransCheckoutUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                },
                body: JSON.stringify({
                    items: cart.map(({ product, quantity }) => ({ product_id: product.id, quantity })),
                    discount_percent: numericValue('discountPercent'),
                    discount_amount: Math.round(numericValue('discountAmount')),
                    tax: Math.round(numericValue('tax')),
                    other_fee: Math.round(numericValue('otherFee')),
                    customer_type: document.getElementById('customerType').value,
                    customer_contact: document.getElementById('customerContact').value.trim(),
                }),
            });
            const data = await response.json();

            if (!response.ok) {
                const firstError = Object.values(data.errors || {}).flat()[0];
                throw new Error(firstError || data.message || 'Checkout Midtrans gagal dibuat.');
            }

            activeSnapToken = data.snap_token;
            activeMidtransStatusUrl = data.status_url;
            setMidtransLocked(true);
            button.textContent = 'LANJUTKAN PEMBAYARAN';
            button.disabled = false;
            document.getElementById('transactionNumber').textContent = data.order_number;
            showMessage(`Order ${data.order_number} menunggu pembayaran sebesar ${rupiah(data.total)}.`);
            openSnapPayment();
        } catch (error) {
            button.disabled = false;
            showMessage(error.message, true);
        }
    }

    async function resumeTransaction(button) {
        try {
            const response = await fetch(button.dataset.heldUrl, {
                headers: { 'Accept': 'application/json' },
            });
            const data = await response.json();
            if (!response.ok) throw new Error(data.message || 'Transaksi tidak dapat dilanjutkan.');

            cart = data.items.flatMap((item) => {
                const product = productById.get(Number(item.product_id));
                return product ? [{ product, quantity: Number(item.quantity) }] : [];
            });
            currentOrderId = data.order_id;
            document.getElementById('transactionNumber').textContent = data.order_number;
            document.getElementById('discountPercent').value = data.discount_percent || 0;
            document.getElementById('discountAmount').value = data.discount_amount || 0;
            document.getElementById('tax').value = data.tax || 0;
            document.getElementById('otherFee').value = data.other_fee || 0;
            document.getElementById('customerType').value = data.customer_type || 'Umum';
            document.getElementById('customerContact').value = data.customer_contact || '';
            paymentInput.value = '';
            setPaymentMethod(data.payment_method || 'Tunai');
            renderCart();
            showMessage(`${data.order_number} dilanjutkan.`);
            searchInput.focus();
        } catch (error) {
            showMessage(error.message, true);
        }
    }

    function cancelTransaction() {
        if (activeSnapToken) {
            showMessage('Order Midtrans sedang pending. Batalkan sesi melalui Snap atau tunggu notifikasi status.', true);
            return;
        }

        if (!window.confirm('Batalkan transaksi ini?')) return;
        const wasResumed = currentOrderId !== null;
        cart = [];
        currentOrderId = null;
        document.getElementById('transactionNumber').textContent = 'Transaksi baru';
        paymentInput.value = '';
        document.getElementById('discountPercent').value = 0;
        document.getElementById('discountAmount').value = 0;
        document.getElementById('tax').value = 0;
        document.getElementById('otherFee').value = 0;
        document.getElementById('customerContact').value = '';
        document.getElementById('customerType').value = 'Umum';
        searchInput.value = '';
        results.hidden = true;
        setPaymentMethod('Tunai');
        showMessage(wasResumed
            ? 'Transaksi aktif dibatalkan; salinan yang ditahan tetap tersedia.'
            : 'Transaksi dibatalkan.');
        renderCart();
    }

    document.getElementById('searchButton').addEventListener('click', searchProducts);
    searchInput.addEventListener('input', searchProducts);
    searchInput.addEventListener('keydown', (event) => {
        if (event.key !== 'Enter') return;
        event.preventDefault();
        const query = searchInput.value.trim().toLocaleLowerCase('id');
        const exact = products.find((product) => [product.code, product.barcode]
            .some((value) => value && value.toLocaleLowerCase('id') === query));
        const matches = searchProducts();
        if (exact) addToCart(exact);
        else if (matches.length === 1 && matches[0].stock > 0) addToCart(matches[0]);
    });

    cartBody.addEventListener('click', (event) => {
        const button = event.target.closest('[data-action]');
        if (!button) return;
        const item = cart.find((entry) => Number(entry.product.id) === Number(button.dataset.id));
        if (!item) return;
        if (button.dataset.action === 'remove' || (button.dataset.action === 'decrease' && item.quantity === 1)) {
            cart = cart.filter((entry) => entry !== item);
        } else if (button.dataset.action === 'increase') {
            if (item.quantity >= item.product.stock) {
                showMessage(`Stok ${item.product.name} hanya ${item.product.stock}.`, true);
                return;
            }
            item.quantity += 1;
        } else {
            item.quantity -= 1;
        }
        renderCart();
    });

    cartBody.addEventListener('change', (event) => {
        const input = event.target.closest('[data-quantity-id]');
        if (!input) return;
        const item = cart.find((entry) => Number(entry.product.id) === Number(input.dataset.quantityId));
        if (item) item.quantity = Math.max(1, Math.min(item.product.stock, Number.parseInt(input.value, 10) || 1));
        renderCart();
    });

    document.querySelectorAll('#discountPercent, #discountAmount, #tax, #otherFee, #payment')
        .forEach((input) => input.addEventListener('input', updateSummary));
    document.querySelectorAll('[data-payment-method]').forEach((button) => {
        button.addEventListener('click', () => setPaymentMethod(button.dataset.paymentMethod));
    });
    document.querySelectorAll('[data-quick-amount]').forEach((button) => {
        button.addEventListener('click', () => {
            paymentInput.value = button.dataset.quickAmount === 'exact' ? totals().grandTotal : button.dataset.quickAmount;
            updateSummary();
            paymentInput.focus();
        });
    });
    document.getElementById('holdButton').addEventListener('click', () => saveTransaction('held'));
    document.getElementById('payButton').addEventListener('click', () => saveTransaction('completed'));
    document.getElementById('midtransButton').addEventListener('click', startMidtransCheckout);
    document.getElementById('cancelButton').addEventListener('click', cancelTransaction);
    document.getElementById('heldOrders').addEventListener('click', (event) => {
        const button = event.target.closest('.resume-order');
        if (button) resumeTransaction(button);
    });
    document.getElementById('receiptRetry').addEventListener('click', async (event) => {
        const button = event.currentTarget;
        button.disabled = true;
        try {
            const response = await fetch(button.dataset.url, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                },
            });
            const data = await response.json();
            if (!response.ok) throw new Error(data.message || 'Cetak ulang gagal.');
            button.hidden = true;
            showMessage(data.message);
            window.setTimeout(() => window.location.reload(), 1200);
        } catch (error) {
            showMessage(error.message, true);
        } finally {
            button.disabled = false;
        }
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'F2') {
            event.preventDefault();
            searchInput.focus();
        } else if (event.key === 'F4') {
            event.preventDefault();
            paymentInput.focus();
        } else if (event.key === 'Escape') {
            event.preventDefault();
            cancelTransaction();
        }
    });

    document.getElementById('currentDate').textContent = new Date().toLocaleString('id-ID');
    updateSummary();
    renderCart();
})();