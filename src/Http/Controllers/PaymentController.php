<?php

namespace Webkul\Iyzico\Http\Controllers;

use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Iyzipay\Model\Address;
use Iyzipay\Model\BasketItem;
use Iyzipay\Model\BasketItemType;
use Iyzipay\Model\Buyer;
use Iyzipay\Model\CheckoutForm;
use Iyzipay\Model\CheckoutFormInitialize;
use Iyzipay\Model\PaymentGroup;
use Iyzipay\Request\CreateCheckoutFormInitializeRequest;
use Iyzipay\Request\RetrieveCheckoutFormRequest;
use Webkul\Checkout\Facades\Cart;
use Webkul\Checkout\Models\Cart as CartModel;
use Webkul\Iyzico\Constants\PaymentSource;
use Webkul\Iyzico\Helpers\Ipn;
use Webkul\Iyzico\Helpers\IyzicoApi;
use Webkul\Iyzico\Models\IyzicoTransaction;
use Webkul\Iyzico\Repositories\IyzicoTransactionRepository;
use Webkul\Sales\Repositories\InvoiceRepository;
use Webkul\Sales\Repositories\OrderRepository;
use Webkul\Sales\Transformers\OrderResource;

class PaymentController extends Controller
{
    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct(
        protected OrderRepository $orderRepository,
        protected InvoiceRepository $invoiceRepository,
        protected Ipn $ipnHelper,
        protected IyzicoApi $iyzicoApi,
        protected IyzicoTransactionRepository $transactionRepository
    ) {
        //
    }

    /**
     * Redirects to the Iyzico server.
     */
    public function redirect(Request $request): View|Factory|RedirectResponse
    {
        $cart = Cart::getCart();

        if (! $cart || ! $cart->billing_address) {
            return redirect()->route('shop.checkout.cart.index')->with('error', 'Billing address is required.');
        }

        $user = auth()->user();

        if (! $user) {
            return redirect()->route('shop.checkout.cart.index')->with('error', 'User not authenticated.');
        }

        $paidPrice = round((float) $cart->grand_total, 2);

        if ($paidPrice <= 0) {
            return redirect()->route('shop.checkout.cart.index')->with('error', 'Invalid cart total.');
        }

        $conversationId = 'IYZIPAY_'.Str::uuid()->toString();

        $transaction = $this->transactionRepository->create([
            'token'           => Str::uuid()->toString(),
            'conversation_id' => $conversationId,
            'cart_id'         => $cart->id,
            'customer_id'     => $user->id,
            'amount'          => $paidPrice,
            'currency'        => $cart->cart_currency_code,
            'status'          => IyzicoTransaction::STATUS_PENDING,
        ]);

        $billing = $cart->billing_address;
        $shipping = $cart->shipping_address ?? $billing;

        $requestIyzico = new CreateCheckoutFormInitializeRequest();
        $requestIyzico->setLocale(app()->getLocale());
        $requestIyzico->setConversationId($conversationId);
        $requestIyzico->setCurrency($cart->cart_currency_code);
        $requestIyzico->setBasketId((string) $cart->id);
        $requestIyzico->setPaymentGroup(PaymentGroup::PRODUCT);
        $requestIyzico->setCallbackUrl(route('iyzico.callback'));
        $requestIyzico->setEnabledInstallments([1, 2, 3, 4, 6, 9, 12]);
        $requestIyzico->setPaymentSource(PaymentSource::CODENTEQ);

        $buyer = new Buyer();
        $buyer->setId((string) $user->id);
        $buyer->setName($cart->customer_first_name ?: $user->first_name);
        $buyer->setSurname($cart->customer_last_name ?: $user->last_name);
        $buyer->setGsmNumber($user->phone ?: ($billing->phone ?: '+905000000000'));
        $buyer->setEmail($user->email);
        $buyer->setIdentityNumber('11111111111');
        $buyer->setLastLoginDate((string) $cart->created_at);
        $buyer->setRegistrationDate((string) $user->created_at);
        $buyer->setRegistrationAddress($billing->address ?: 'N/A');
        $buyer->setIp($request->ip() ?: '127.0.0.1');
        $buyer->setCity($billing->city ?: 'Istanbul');
        $buyer->setCountry($billing->country ?: 'TR');
        $buyer->setZipCode($billing->postcode ?: '34000');

        $requestIyzico->setBuyer($buyer);

        $shippingAddress = new Address();
        $shippingAddress->setContactName(trim(($shipping->first_name ?? $cart->customer_first_name).' '.($shipping->last_name ?? $cart->customer_last_name)));
        $shippingAddress->setCity($shipping->city ?: 'Istanbul');
        $shippingAddress->setCountry($shipping->country ?: 'TR');
        $shippingAddress->setAddress($shipping->address ?: 'N/A');
        $shippingAddress->setZipCode($shipping->postcode ?: '34000');
        $requestIyzico->setShippingAddress($shippingAddress);

        $billingAddress = new Address();
        $billingAddress->setContactName(trim(($billing->first_name ?? $cart->customer_first_name).' '.($billing->last_name ?? $cart->customer_last_name)));
        $billingAddress->setCity($billing->city ?: 'Istanbul');
        $billingAddress->setCountry($billing->country ?: 'TR');
        $billingAddress->setAddress($billing->address ?: 'N/A');
        $billingAddress->setZipCode($billing->postcode ?: '34000');
        $requestIyzico->setBillingAddress($billingAddress);

        $basketItems = [];
        $basketTotalCents = 0;

        foreach ($cart->items as $product) {
            $itemPriceCents = (int) round(((float) $product->total) * 100);

            if ($itemPriceCents <= 0) {
                continue;
            }

            $basketTotalCents += $itemPriceCents;

            $basketItem = new BasketItem();
            $basketItem->setId((string) $product->id);
            $basketItem->setName($product->name);
            $basketItem->setCategory1($product->getTypeInstance()->isStockable() ? 'PHYSICAL_GOODS' : 'DIGITAL_GOODS');
            $basketItem->setCategory2($product->getTypeInstance()->isStockable() ? 'PHYSICAL_GOODS' : 'DIGITAL_GOODS');
            $basketItem->setItemType($product->getTypeInstance()->isStockable() ? BasketItemType::PHYSICAL : BasketItemType::VIRTUAL);
            $basketItem->setPrice(number_format($itemPriceCents / 100, 2, '.', ''));
            $basketItems[] = $basketItem;
        }

        if (empty($basketItems)) {
            $fallbackCents = (int) round($paidPrice * 100);
            $basketTotalCents = $fallbackCents;

            $basketItem = new BasketItem();
            $basketItem->setId('cart-'.$cart->id);
            $basketItem->setName('Order #'.$cart->id);
            $basketItem->setCategory1('PHYSICAL_GOODS');
            $basketItem->setCategory2('PHYSICAL_GOODS');
            $basketItem->setItemType(BasketItemType::PHYSICAL);
            $basketItem->setPrice(number_format($fallbackCents / 100, 2, '.', ''));
            $basketItems[] = $basketItem;
        }

        $requestIyzico->setPrice(number_format($basketTotalCents / 100, 2, '.', ''));
        $requestIyzico->setPaidPrice(number_format($paidPrice, 2, '.', ''));
        $requestIyzico->setBasketItems($basketItems);

        try {
            $checkoutFormInitialize = CheckoutFormInitialize::create($requestIyzico, $this->iyzicoApi->options());
        } catch (\Throwable $e) {
            report($e);
            $transaction->markAsFailed();

            return redirect()->route('shop.checkout.cart.index')
                ->with('error', 'Iyzico payment initialization failed.');
        }

        if ($checkoutFormInitialize->getStatus() !== 'success') {
            logger()->error('Iyzico checkout form initialize failed', [
                'error_code'    => $checkoutFormInitialize->getErrorCode(),
                'error_message' => $checkoutFormInitialize->getErrorMessage(),
            ]);

            $transaction->markAsFailed();

            return redirect()->route('shop.checkout.cart.index')
                ->with('error', $checkoutFormInitialize->getErrorMessage() ?: 'Iyzico payment initialization failed.');
        }

        $paymentForm = $checkoutFormInitialize->getCheckoutFormContent();
        $paymentPageUrl = $checkoutFormInitialize->getPaymentPageUrl().'&iframe=true';
        $checkoutFormInitialize->setPaymentPageUrl($paymentPageUrl);

        return view('iyzico::iyzico-form', compact('paymentForm'));
    }

    /**
     * Handle the callback from Iyzico after payment attempt.
     */
    public function callback(Request $request): Response
    {
        $iyzicoToken = $request->input('token');

        if (empty($iyzicoToken)) {
            return $this->topRedirectResponse(route('iyzico.cancel'));
        }

        try {
            $requestIyzico = new RetrieveCheckoutFormRequest();
            $requestIyzico->setLocale(app()->getLocale());
            $requestIyzico->setToken($iyzicoToken);
            $checkoutForm = CheckoutForm::retrieve($requestIyzico, $this->iyzicoApi->options());
        } catch (\Throwable $e) {
            report($e);

            return $this->topRedirectResponse(route('iyzico.cancel'));
        }

        $conversationId = $checkoutForm->getConversationId();
        $basketId = $checkoutForm->getBasketId();

        $transaction = $conversationId
            ? $this->transactionRepository->findByConversationId($conversationId)
            : $this->transactionRepository->findOneWhere([
                'cart_id' => $basketId,
                'status'  => IyzicoTransaction::STATUS_PENDING,
            ]);

        if (! $transaction) {
            logger()->warning('Iyzico callback received for unknown transaction', [
                'conversation_id' => $conversationId,
                'basket_id'       => $basketId,
            ]);

            return $this->topRedirectResponse(route('iyzico.cancel'));
        }

        $isPaid = $checkoutForm->getStatus() === 'success'
            && $checkoutForm->getPaymentStatus() === 'SUCCESS';

        $paidAmount = (float) $checkoutForm->getPaidPrice();
        $expectedAmount = (float) $transaction->amount;
        $currencyMatches = empty($transaction->currency)
            || strtoupper((string) $checkoutForm->getCurrency()) === strtoupper((string) $transaction->currency);

        $paymentItems = $checkoutForm->getPaymentItems();
        $paymentTransactionId = is_array($paymentItems) && ! empty($paymentItems)
            ? $paymentItems[0]->getPaymentTransactionId()
            : null;

        if ($isPaid && $currencyMatches && ($paidAmount + 0.01 >= $expectedAmount)) {
            $transaction->update([
                'status'                 => IyzicoTransaction::STATUS_COMPLETED,
                'payment_id'             => $checkoutForm->getPaymentId(),
                'payment_transaction_id' => $paymentTransactionId,
            ]);

            $url = route('iyzico.success', ['token' => $transaction->token]);
        } else {
            logger()->warning('Iyzico payment verification failed', [
                'transaction_id' => $transaction->id,
                'status'         => $checkoutForm->getStatus(),
                'payment_status' => $checkoutForm->getPaymentStatus(),
                'paid_price'     => $paidAmount,
                'expected_price' => $expectedAmount,
                'error_message'  => $checkoutForm->getErrorMessage(),
            ]);

            $transaction->markAsFailed();
            $url = route('iyzico.cancel');
        }

        return $this->topRedirectResponse($url);
    }

    /**
     * Place an order and redirect to the success page.
     *
     * @throws \Exception
     */
    public function success(Request $request): RedirectResponse
    {
        $token = $request->query('token');

        if (! $token) {
            return redirect()->route('shop.checkout.cart.index');
        }

        $orderId = DB::transaction(function () use ($token) {
            $transaction = IyzicoTransaction::where('token', $token)
                ->lockForUpdate()
                ->first();

            if (! $transaction || $transaction->status !== IyzicoTransaction::STATUS_COMPLETED) {
                return null;
            }

            if ($transaction->order_id) {
                return $transaction->order_id;
            }

            $cart = CartModel::with([
                'items', 'items.children', 'items.product',
                'billing_address', 'shipping_address',
                'shipping_rates', 'payment', 'channel', 'customer',
            ])->find($transaction->cart_id);

            if (! $cart) {
                return null;
            }

            $data = (new OrderResource($cart))->jsonSerialize();

            $order = $this->orderRepository->create($data);

            $transaction->update(['order_id' => $order->id]);

            if ($order->canInvoice()) {
                $this->invoiceRepository->create($this->prepareInvoiceData($order));
            }

            $cart->update(['is_active' => false]);

            return $order->id;
        });

        if (! $orderId) {
            return redirect()->route('shop.checkout.cart.index');
        }

        Cart::deActivateCart();

        session()->flash('order_id', $orderId);

        return redirect()->route('shop.checkout.onepage.success');
    }

    /**
     * Redirect to the cart page with error message.
     */
    public function failure(): RedirectResponse
    {
        session()->flash('error', 'Iyzico payment was either cancelled or the transaction failed.');

        return redirect()->route('shop.checkout.cart.index');
    }

    /**
     * Safely redirect the top-level window out of the Iyzico iframe.
     */
    protected function topRedirectResponse(string $url): Response
    {
        $safeUrl = json_encode($url, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);

        return response('<script>window.top.location.href = '.$safeUrl.';</script>');
    }

    /**
     * Prepares order's invoice data for creation.
     */
    protected function prepareInvoiceData($order): array
    {
        $invoiceData = [
            'order_id' => $order->id,
            'invoice'  => ['items' => []],
        ];

        foreach ($order->items as $item) {
            $invoiceData['invoice']['items'][$item->id] = $item->qty_to_invoice;
        }

        return $invoiceData;
    }
}
