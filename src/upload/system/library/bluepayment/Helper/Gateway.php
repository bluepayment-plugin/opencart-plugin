<?php

namespace BluePayment\Helper;

require_once DIR_SYSTEM . '/library/bluemedia-sdk-php/index.php';

use BlueMedia\OnlinePayments\Model\Gateway as GatewayModel;
use Registry;
use BlueMedia\OnlinePayments\Gateway as BlueMediaGateway;

final class Gateway
{
    private $registry;
    private $visaEnabled = [];

    public function __construct(Registry $registry)
    {
        $this->registry = $registry;

        $this->registry->get('load')->library('bluepayment/Provider/ConfigProvider');
    }

    public function isVisaEnabled(string $currency): bool
    {
        if (isset($this->visaEnabled[$currency])) {
            return $this->visaEnabled[$currency];
        }

        try {
            $credentials = $this->registry->get('ServiceCredentialsProvider')->getCurrencyServiceCredentials($currency);
            $blueMediaGateway = new BlueMediaGateway(
                $credentials->getServiceId(),
                $credentials->getSharedKey(),
                $this->registry->get('ConfigProvider')->getGatewayMode()
            );
            $id = GatewayModel::GATEWAY_ID_VISA_MOBILE;
            $gateways = $blueMediaGateway->doGatewayList($currency, $id)->getGateways();
            $this->visaEnabled[$currency] = isset($gateways[$id])
                && $this->isAvailable($gateways[$id], $currency);
        } catch (\Throwable $e) {
            $this->visaEnabled[$currency] = false;
            $log = $this->registry->get('log');
            if ($log) {
                $log->write('Autopay gateway list unavailable for ' . $currency . ' (' . get_class($e) . ')');
            }
        }

        return $this->visaEnabled[$currency];
    }

    private function isAvailable(GatewayModel $gateway, $currency): bool
    {
        if ($gateway->getState() !== 'OK') {
            return false;
        }

        foreach ($gateway->getCurrencies() as $item) {
            if ($item->getCurrency() === $currency) {
                return true;
            }
        }

        return false;
    }
}
