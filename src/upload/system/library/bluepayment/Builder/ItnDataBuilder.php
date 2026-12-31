<?php

namespace BluePayment\Builder;

use InvalidArgumentException;
use SimpleXMLElement;

final class ItnDataBuilder
{
    public function parse($encoded): SimpleXMLElement
    {
        $raw = is_string($encoded) ? base64_decode($encoded, true) : false;
        if (!$raw || strpos($raw, "\0") !== false || stripos($raw, '<!DOCTYPE') !== false) {
            throw new InvalidArgumentException('Invalid ITN payload.');
        }

        $xml = simplexml_load_string($raw, SimpleXMLElement::class,
            LIBXML_NONET | LIBXML_NOCDATA | LIBXML_NOERROR | LIBXML_NOWARNING);
        if ($xml === false || $xml->getName() !== 'transactionList' || $xml->getDocNamespaces(true)) {
            throw new InvalidArgumentException('Invalid ITN XML.');
        }

        return $xml;
    }

    public function build(SimpleXMLElement $xml): array
    {
        if (!isset($xml->transactions->transaction) || count($xml->transactions->children()) !== 1) {
            throw new InvalidArgumentException('Expected one ITN transaction.');
        }

        $transaction = $xml->transactions->transaction;
        $names = [];
        foreach ($transaction->children() as $child) {
            $names[] = $child->getName();
        }

        if (array_slice($names, 0, 4) !== ['orderID', 'remoteID', 'amount', 'currency']
            || !preg_match('/^[1-9][0-9]*$/D', (string)$xml->serviceID)
            || !preg_match('/^[1-9][0-9]*-[0-9]+$/D', (string)$transaction->orderID)
            || !preg_match('/^[A-Za-z0-9_-]{1,64}$/D', (string)$transaction->remoteID)
            || !preg_match('/^[A-Z]{3}$/D', (string)$transaction->currency)
            || !preg_match('/^[0-9]+\.[0-9]{2}$/D', (string)$transaction->amount)
            || !preg_match('/^[0-9]{14}$/D', (string)$transaction->paymentDate)
            || !in_array((string)$transaction->paymentStatus, ['PENDING', 'SUCCESS', 'FAILURE'], true)
            || !preg_match('/^[a-f0-9]{64}$/D', (string)$xml->hash)) {
            throw new InvalidArgumentException('Invalid ITN fields.');
        }

        $values = [];
        $this->collect($xml, $values);
        return $values;
    }

    private function collect(SimpleXMLElement $node, array &$values): void
    {
        $value = (string)$node;
        if (count($node->attributes()) || strpos($value, '|') !== false) {
            throw new InvalidArgumentException('Invalid ITN value.');
        }

        if (!count($node)) {
            if ($value !== '' && $node->getName() !== 'hash') {
                $values[] = $value;
            }
            return;
        }

        if (trim($value) !== '' || $node->getName() === 'hash') {
            throw new InvalidArgumentException('Invalid ITN container.');
        }

        $seen = [];
        foreach ($node->children() as $name => $child) {
            if (isset($seen[$name]) && $node->getName() !== 'verificationStatusReasons') {
                throw new InvalidArgumentException('Duplicate ITN field.');
            }
            if ($name === 'transactionList' || ($name === 'hash' && $node->getName() !== 'transactionList')) {
                throw new InvalidArgumentException('Unexpected ITN structure.');
            }
            $seen[$name] = true;
            $this->collect($child, $values);
        }
    }
}
