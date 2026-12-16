<?php

namespace Webkul\Iyzico\Listeners;

use Iyzipay\Model\Refund as RefundModel;
use Iyzipay\Request\CreateRefundRequest;
use Webkul\Iyzico\Helpers\IyzicoApi;
use Webkul\Iyzico\Models\IyzicoTransaction;

class Refund
{
    /**
     * Create a new listener instance.
     *
     * @return void
     */
    public function __construct(
        protected IyzicoApi $iyzicoApi
    ) {
        //
    }

    /**
     * After refund is created.
     */
    public function afterCreated(\Webkul\Sales\Contracts\Refund $refund): void
    {
        $this->refundOrder($refund);
    }

    /**
     * Process refund via Iyzico API.
     */
    public function refundOrder(\Webkul\Sales\Contracts\Refund $refund): void
    {
        $order = $refund->order;

        if (! $order || $order->payment?->method !== 'iyzico') {
            return;
        }

        if ($refund->total_qty <= 0) {
            return;
        }

        $transaction = IyzicoTransaction::where('order_id', $order->id)->first();

        if (! $transaction || ! $transaction->payment_transaction_id) {
            logger()->warning('Iyzico refund skipped: missing transaction ID', ['order_id' => $order->id]);

            return;
        }

        try {
            $request = new CreateRefundRequest();
            $request->setIp(request()->ip() ?: '127.0.0.1');
            $request->setPrice(number_format((float) $refund->grand_total, 2, '.', ''));
            $request->setPaymentTransactionId($transaction->payment_transaction_id);
            $request->setLocale(app()->getLocale());
            $request->setCurrency($refund->order_currency_code);

            $response = RefundModel::create($request, $this->iyzicoApi->options());

            if ($response->getStatus() !== 'success') {
                logger()->error('Iyzico refund failed', [
                    'order_id'      => $order->id,
                    'error_code'    => $response->getErrorCode(),
                    'error_message' => $response->getErrorMessage(),
                ]);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
