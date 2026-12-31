<?php

require_once DIR_SYSTEM . '/library/bluemedia-sdk-php/index.php';
require_once __DIR__ . '/bluepayment_base.php';

use BlueMedia\OnlinePayments\Action\ITN\Transformer;
use BlueMedia\OnlinePayments\Model\ItnIn;
use BlueMedia\OnlinePayments\Util\Formatter;
use Psr\Log\LogLevel;
use BlueMedia\OnlinePayments\Gateway;

class ControllerExtensionPaymentBluepayment extends ControllerExtensionPaymentBluepaymentBase
{
    public function processCheckout(): void
    {
        if (!isset($this->session->data['order_id']) || !$this->ServiceCredentialsProvider->currencyServiceExists()) {
            $this->response->redirect($this->url->link('account/login', '', true));
        }

        $this->load->model('checkout/order');
        $this->load->library('bluepayment/Builder/TransactionBuilder');

        $orderInfo = $this->model_checkout_order->getOrder($this->session->data['order_id']);

        try {
            if ($orderInfo === false) {
                throw new Exception(sprintf('Order not found %s', $this->session->data['order_id']));
            }

            $credentials = $this->ServiceCredentialsProvider->getCurrencyServiceCredentials();

            $gateway = new Gateway(
                $credentials->getServiceId(),
                $credentials->getSharedKey(),
                $this->getGatewayMode()
            );

            /** @var \BlueMedia\OnlinePayments\Model\TransactionInit $transactionData */
            $transactionData = $this->TransactionBuilder->build(
                $orderInfo,
                $credentials->getServiceId(),
                $this->request->post
            );

            $this->model_checkout_order->addOrderHistory(
                $this->session->data['order_id'],
                $this->config->get('payment_bluepayment_status_pending'),
                $this->language->get('text_history_payment_pending')
            );

            $this->Logger->log(
                LogLevel::INFO,
                'Data in ' . __METHOD__,
                [
                    'Transation Data' => json_encode($transactionData->toArray()),
                ]
            );

            $result = $gateway->doInitTransaction($transactionData);

            $redirectUrl = property_exists($result, 'redirecturl') ? (string)$result->redirecturl : null;

            $response = [
                'redirect' => $redirectUrl,
                'order_id' => $this->session->data['order_id'],
            ];

            $this->response->addHeader('Content-Type: application/json');
            $this->response->setOutput(json_encode($response));
        } catch (Throwable $e) {
            $this->Logger->log(
                LogLevel::WARNING,
                'Exception in ' . __METHOD__,
                [
                    'Order ID' => $this->session->data['order_id'],
                    'data' => $e
                ]
            );

            $this->response->redirect($this->url->link('checkout/failure', '', true));
        }
    }

    public function paymentReturn(): void
    {
        $this->response->redirect($this->url->link('checkout/success', '', true));
    }

    private function addLangContents(): void
    {
        $this->view_data['text_button_checkout'] = $this->language->get('text_button_checkout');
        $this->view_data['text_information_redirect'] = $this->language->get('text_information_redirect');
        $this->view_data['text_information_payment_regulations'] = $this->language->get('text_information_payment_regulations');
    }

    private function getGatewayMode(): string
    {
        return (int) $this->config->get('payment_bluepayment_test_mode') === 1
            ? Gateway::MODE_SANDBOX
            : Gateway::MODE_LIVE;
    }

    public function processItn(): void
    {
        $orderId = null;

        try {
            $this->load->library('bluepayment/Builder/ItnDataBuilder');
            $builder = $this->ItnDataBuilder;
            $xml = $builder->parse($_POST['transactions'] ?? null);
            $signedFields = $builder->build($xml);
            $transaction = Transformer::toModel($xml);
            $gateway = $this->createItnGateway($transaction->getCurrency(), (string)$xml->serviceID);

            // The SDK verifies the signature here. Send the confirmation only after handling the order.
            $response = $gateway->doItnInResponse($transaction, true, $signedFields);

            $orderId = $this->ParamSuffixer->removeSuffix($transaction->getOrderId());
            $order = $this->getValidatedOrder($orderId, $transaction);
            $this->handlePaymentStatus($transaction->getPaymentStatus(), $order);

            $this->Logger->log(LogLevel::INFO, 'ITN response in ' . __METHOD__, ['Order ID' => $orderId]);
            $this->response->setOutput($response);
        } catch (Throwable $e) {
            $this->Logger->log(LogLevel::WARNING, 'Exception in ' . __METHOD__, [
                'Order ID' => $orderId,
                'reason' => $e->getMessage()
            ]);
            http_response_code(400);
            $this->response->setOutput('');
        }
    }

    private function createItnGateway($currency, $serviceId): Gateway
    {
        if ($currency === '') {
            throw new \InvalidArgumentException('Missing ITN currency.');
        }

        $credentials = $this->ServiceCredentialsProvider->getCurrencyServiceCredentials($currency);
        if ((string)$credentials->getServiceId() !== $serviceId) {
            throw new \InvalidArgumentException('Invalid ITN service.');
        }

        return new Gateway($credentials->getServiceId(), $credentials->getSharedKey(), $this->getGatewayMode());
    }

    private function getValidatedOrder($orderId, ItnIn $transaction): array
    {
        $order = $this->model_checkout_order->getOrder($orderId);
        if (!$order || (int)$order['order_status_id'] <= 0 || (string)$order['order_id'] !== $orderId) {
            throw new \InvalidArgumentException('Invalid ITN order.');
        }

        if ($order['currency_code'] !== $transaction->getCurrency() || $order['currency_value'] <= 0) {
            throw new \InvalidArgumentException('ITN currency mismatch.');
        }

        $amount = $this->currency->format($order['total'], $order['currency_code'], $order['currency_value'], false);
        if ($amount <= 0 || Formatter::formatAmount($amount) !== $transaction->getAmount()) {
            throw new \InvalidArgumentException('ITN amount mismatch.');
        }

        return $order;
    }

    private function handlePaymentStatus($status, array $order): void
    {
        $this->load->library('bluepayment/Service/Itn/Result/Result');
        $this->load->library('bluepayment/Service/Itn/Itn');
        $itn = $this->Itn;

        foreach (['Failure', 'Success', 'Pending'] as $name) {
            $this->load->library('bluepayment/Service/Itn/Result/' . $name);
            $itn->addResult($this->{$name});
        }

        $itn->handle($status, (int)$order['order_id'], (int)$order['order_status_id']);
    }
}
