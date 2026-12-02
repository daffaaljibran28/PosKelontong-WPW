<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    <title>Kasir Retail POS</title>

    <link rel="stylesheet" href="{{ asset('css/kasir.css') }}">
</head>

<body>

<div class="pos-container">

    <!-- HEADER -->
    <header class="header">
        <div>
            <div class="store-name">TOKO RETAIL MAKMUR</div>

            <div class="store-info">
                Jl. Contoh No. 123 • Jember • Telp. 0812-xxxx-xxxx
            </div>
            <div class="store-info">Kasir: {{ auth()->user()->name }}</div>
        </div>

        <div class="transaction-info">
            <div>No. Transaksi</div>

            <div class="transaction-number" id="transactionNumber">
                Transaksi baru
            </div>

            <div id="currentDate"></div>
        </div>
    </header>


    <!-- MAIN -->
    <main class="main">

        <!-- LEFT -->
        <section>

            <!-- SEARCH -->
            <div class="card">

                <div class="card-header">
                    Tambah Barang
                </div>

                <div class="card-body">

                    <div class="search-area">

                        <div class="search-input">

                            <input
                                type="text"
                                id="searchProduct"
                                placeholder="Cari nama barang / kode / barcode..."
                                autocomplete="off"
                            >

                            <div
                                class="product-results"
                                id="productResults"
                                hidden>
                            </div>

                        </div>

                        <button
                            id="searchButton"
                            class="btn btn-primary"
                            type="button">
                            Cari
                        </button>

                    </div>


                    <!-- CUSTOMER -->
                    <div class="customer-area">

                        <div class="form-group">

                            <label>Pelanggan</label>

                            <select id="customerType" class="form-control">

                                <option value="Umum">Umum</option>
                                <option value="Pelanggan Member">Pelanggan Member</option>
                                <option value="Member VIP">Member VIP</option>

                            </select>

                        </div>


                        <div class="form-group">

                            <label>No. Member / HP</label>

                            <input
                                type="text"
                                id="customerContact"
                                class="form-control"
                                placeholder="Opsional"
                            >

                        </div>

                    </div>

                </div>

            </div>


            <!-- CART -->
            <div class="card" style="margin-top: 15px">

                <div class="card-header">

                    <div style="display: flex; justify-content: space-between; align-items: center;">

                        <span>Keranjang Belanja</span>

                        <span id="itemCount">
                            0 Item
                        </span>

                    </div>

                </div>


                <div class="table-wrapper">

                    <table>

                        <thead>

                            <tr>

                                <th width="40">No</th>

                                <th>Barang</th>

                                <th width="100">Harga</th>

                                <th width="120" class="text-center">
                                    Qty
                                </th>

                                <th width="120" class="text-right">
                                    Subtotal
                                </th>

                                <th width="40"></th>

                            </tr>

                        </thead>


                        <tbody id="cartBody">

                            <tr id="emptyRow">

                                <td colspan="6" class="empty-cart">

                                    Keranjang masih kosong.

                                    <br>

                                    Silakan cari atau scan barang.

                                </td>

                            </tr>

                        </tbody>

                    </table>

                </div>

            </div>

            <div class="card held-card">
                <div class="card-header">Transaksi Ditahan <span id="heldCount">{{ $heldOrders->count() }}</span></div>
                <div class="held-list" id="heldOrders">
                    @forelse ($heldOrders as $heldOrder)
                        <div class="held-row">
                            <div>
                                <strong>{{ $heldOrder->order_number }}</strong>
                                <small>{{ $heldOrder->items->sum('quantity') }} item · Rp {{ number_format($heldOrder->total, 0, ',', '.') }}</small>
                            </div>
                            <button
                                type="button"
                                class="btn btn-outline resume-order"
                                data-held-url="{{ route('kasir.transaksi.held.show', $heldOrder) }}"
                            >Lanjutkan</button>
                        </div>
                    @empty
                        <p class="held-empty">Belum ada transaksi yang ditahan.</p>
                    @endforelse
                </div>
            </div>

        </section>


        <!-- RIGHT -->
        <aside>

            <!-- RINGKASAN PEMBAYARAN -->
            <div class="card">

                <div class="card-header">
                    Ringkasan Pembayaran
                </div>

                <div class="card-body">

                    <div class="payment-summary">

                        <!-- TOTAL ITEM -->
                        <div class="summary-row">

                            <span>Total Item</span>

                            <strong id="totalQty">
                                0
                            </strong>

                        </div>


                        <!-- SUBTOTAL -->
                        <div class="summary-row">

                            <span>Subtotal</span>

                            <strong id="subtotal">
                                Rp 0
                            </strong>

                        </div>


                        <!-- DISKON PERSEN -->
                        <div class="summary-row">

                            <span>Diskon (%)</span>

                            <input
                                type="number"
                                id="discountPercent"
                                value="0"
                                min="0"
                                max="100"
                                step="0.01"
                            >

                        </div>


                        <!-- DISKON NOMINAL -->
                        <div class="summary-row">

                            <span>Diskon (Rp)</span>

                            <input
                                type="number"
                                id="discountAmount"
                                value="0"
                                min="0"
                            >

                        </div>


                        <!-- PAJAK -->
                        <div class="summary-row">

                            <span>Pajak / PPN</span>

                            <input
                                type="number"
                                id="tax"
                                value="0"
                                min="0"
                            >

                        </div>


                        <!-- BIAYA LAIN -->
                        <div class="summary-row">

                            <span>Biaya Lain</span>

                            <input
                                type="number"
                                id="otherFee"
                                value="0"
                                min="0"
                            >

                        </div>


                        <!-- TOTAL -->
                        <div class="total-box">

                            <div class="total-label">
                                TOTAL AKHIR
                            </div>

                            <div
                                class="total-value"
                                id="grandTotal">
                                Rp 0
                            </div>

                        </div>


                        <!-- PAYMENT -->
                        <div class="payment-box">

                            <div class="payment-label">
                                Uang Dibayar
                            </div>

                            <input
                                type="number"
                                id="payment"
                                class="payment-input"
                                placeholder="0"
                                min="0"
                                step="1"
                            >

                            <div class="quick-payments" aria-label="Nominal pembayaran cepat">
                                <button type="button" data-quick-amount="exact">Uang Pas</button>
                                <button type="button" data-quick-amount="40000">Rp 40.000</button>
                                <button type="button" data-quick-amount="50000">Rp 50.000</button>
                                <button type="button" data-quick-amount="100000">Rp 100.000</button>
                            </div>


                            <div
                                class="payment-label"
                                style="margin-top: 15px">
                                Metode Pembayaran
                            </div>


                            <div class="payment-method">

                                <button type="button" class="active" data-payment-method="Tunai" aria-pressed="true">
                                    Tunai
                                </button>

                                <button type="button" data-payment-method="QRIS" aria-pressed="false">
                                    QRIS
                                </button>

                                <button type="button" data-payment-method="Debit" aria-pressed="false">
                                    Debit
                                </button>

                                <button type="button" data-payment-method="Kredit" aria-pressed="false">
                                    Kredit
                                </button>

                                <button type="button" data-payment-method="E-Wallet" aria-pressed="false">
                                    E-Wallet
                                </button>

                                <button type="button" data-payment-method="Transfer" aria-pressed="false">
                                    Transfer
                                </button>

                            </div>


                            <!-- CHANGE -->
                            <div
                                class="change-box"
                                id="changeBox">

                                <div class="change-label" id="changeLabel">
                                    KEMBALIAN
                                </div>

                                <div
                                    class="change-value"
                                    id="change">
                                    Rp 0
                                </div>

                            </div>

                        </div>


                        <!-- ACTION -->
                        <div class="action-area">

                            <button
                                id="holdButton"
                                class="btn btn-warning"
                                type="button">
                                Tahan
                            </button>

                            <button
                                id="cancelButton"
                                class="btn btn-danger"
                                type="button">
                                Batal
                            </button>

                            <button
                                id="payButton"
                                class="btn btn-success btn-pay"
                                type="button">
                                BAYAR & CETAK
                            </button>

                            <button
                                id="midtransButton"
                                class="btn btn-midtrans btn-pay"
                                type="button">
                                BAYAR VIA MIDTRANS
                            </button>

                        </div>

                    </div>

                </div>

            </div>

        </aside>

    </main>

</div>

<p class="status-message" id="kasirStatus" role="status" aria-live="polite"></p>
<button class="receipt-retry" id="receiptRetry" type="button" hidden>Cetak ulang struk</button>
<a class="receipt-retry" id="midtransReceiptLink" target="_blank" rel="noopener" hidden>Lihat struk pembayaran</a>

@if (config('midtrans.client_key'))
    <script
        src="{{ config('midtrans.is_production') ? 'https://app.midtrans.com/snap/snap.js' : 'https://app.sandbox.midtrans.com/snap/snap.js' }}"
        data-client-key="{{ config('midtrans.client_key') }}"
    ></script>
@endif
<script>
    window.kasirConfig = {
        products: @js($products->map(fn ($product) => [
            'id' => $product->id,
            'code' => $product->sku,
            'barcode' => $product->barcode,
            'name' => $product->name,
            'price' => $product->price,
            'stock' => $product->stock,
        ])->values()),
        storeUrl: @js(route('kasir.transaksi.store')),
        midtransCheckoutUrl: @js(route('kasir.midtrans.checkout')),
        midtransStatusUrlTemplate: @js(route('kasir.midtrans.status', ['order' => '__ORDER__'])),
        midtransConfigured: @js(filled(config('midtrans.server_key')) && filled(config('midtrans.client_key'))),
    };
</script>
<script src="{{ asset('js/kasir.js') }}"></script>

</body>
</html>