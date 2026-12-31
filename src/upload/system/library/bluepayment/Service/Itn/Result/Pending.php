<?php

namespace BluePayment\Service\Itn\Result;

use BlueMedia\OnlinePayments\Model\ItnIn;

final class Pending extends Result
{
    public function canProcess(string $transactionStatus, int $orderStatusId): bool
    {
        return $transactionStatus === ItnIn::PAYMENT_STATUS_PENDING;
    }

    public function process(int $orderId): void
    {
        // Checkout already set the pending status. An ITN can arrive after
        // a final result, so acknowledge it without writing order history.
    }
}
