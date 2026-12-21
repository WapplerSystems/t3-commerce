<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Payment\Sepa;

/**
 * SEPA direct debit file for the bank: ISO 20022 pain.008.001.08 (the version German banks take since November 2023),
 * CORE scheme, one-off mandates (sequence type OOFF – every order has its own mandate), one payment information block
 * with one collection date. Texts are reduced to the SEPA character set.
 */
final class Pain008Builder
{
    private const NS = 'urn:iso:std:iso:20022:tech:xsd:pain.008.001.08';

    /**
     * @param list<array{endToEndId: string, amount: string, mandateId: string, mandateDate: string, name: string, iban: string, remittance: string}> $debits
     *        amount as decimal string in euros, mandateDate as Y-m-d
     */
    public function build(SepaSettings $settings, array $debits, \DateTimeImmutable $collectionDate, string $messageId, \DateTimeImmutable $now): string
    {
        $total = '0.00';
        foreach ($debits as $debit) {
            $total = bcadd($total, $debit['amount'], 2);
        }
        $doc = new \DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = true;
        $root = $doc->appendChild($doc->createElementNS(self::NS, 'Document'));
        $init = $root->appendChild($doc->createElementNS(self::NS, 'CstmrDrctDbtInitn'));

        $header = $this->add($init, 'GrpHdr');
        $this->add($header, 'MsgId', self::text($messageId, 35));
        $this->add($header, 'CreDtTm', $now->format('Y-m-d\TH:i:s'));
        $this->add($header, 'NbOfTxs', (string)count($debits));
        $this->add($header, 'CtrlSum', $total);
        $this->add($this->add($header, 'InitgPty'), 'Nm', self::text($settings->creditorName, 70));

        $info = $this->add($init, 'PmtInf');
        $this->add($info, 'PmtInfId', self::text($messageId . '-1', 35));
        $this->add($info, 'PmtMtd', 'DD');
        $this->add($info, 'BtchBookg', 'true');
        $this->add($info, 'NbOfTxs', (string)count($debits));
        $this->add($info, 'CtrlSum', $total);
        $type = $this->add($info, 'PmtTpInf');
        $this->add($this->add($type, 'SvcLvl'), 'Cd', 'SEPA');
        $this->add($this->add($type, 'LclInstrm'), 'Cd', 'CORE');
        $this->add($type, 'SeqTp', 'OOFF');
        $this->add($info, 'ReqdColltnDt', $collectionDate->format('Y-m-d'));
        $this->add($this->add($info, 'Cdtr'), 'Nm', self::text($settings->creditorName, 70));
        $this->add($this->add($this->add($info, 'CdtrAcct'), 'Id'), 'IBAN', $settings->iban);
        $this->agent($this->add($info, 'CdtrAgt'), $settings->bic);
        $this->add($info, 'ChrgBr', 'SLEV');
        $other = $this->add($this->add($this->add($this->add($info, 'CdtrSchmeId'), 'Id'), 'PrvtId'), 'Othr');
        $this->add($other, 'Id', $settings->creditorId);
        $this->add($this->add($other, 'SchmeNm'), 'Prtry', 'SEPA');

        foreach ($debits as $debit) {
            $tx = $this->add($info, 'DrctDbtTxInf');
            $this->add($this->add($tx, 'PmtId'), 'EndToEndId', self::text($debit['endToEndId'], 35));
            $this->add($tx, 'InstdAmt', bcadd($debit['amount'], '0', 2))->setAttribute('Ccy', 'EUR');
            $mandate = $this->add($this->add($tx, 'DrctDbtTx'), 'MndtRltdInf');
            $this->add($mandate, 'MndtId', self::text($debit['mandateId'], 35));
            $this->add($mandate, 'DtOfSgntr', $debit['mandateDate']);
            $this->agent($this->add($tx, 'DbtrAgt'), '');
            $this->add($this->add($tx, 'Dbtr'), 'Nm', self::text($debit['name'], 70));
            $this->add($this->add($this->add($tx, 'DbtrAcct'), 'Id'), 'IBAN', $debit['iban']);
            $this->add($this->add($tx, 'RmtInf'), 'Ustrd', self::text($debit['remittance'], 140));
        }
        return (string)$doc->saveXML();
    }

    /**
     * SEPA character set: a-z A-Z 0-9 / - ? : ( ) . , ' + and space. Umlauts and accents are transliterated, everything
     * else becomes a space.
     */
    public static function text(string $value, int $max): string
    {
        $value = strtr($value, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'Ä' => 'Ae', 'Ö' => 'Oe', 'Ü' => 'Ue', 'ß' => 'ss', '&' => '+']);
        if (class_exists(\Transliterator::class)) {
            $value = (string)(\Transliterator::create('Any-Latin; Latin-ASCII')?->transliterate($value) ?? $value);
        }
        $value = (string)preg_replace('/[^A-Za-z0-9\/\-?:().,\'+ ]/', ' ', $value);
        $value = trim((string)preg_replace('/ {2,}/', ' ', $value));
        return mb_substr($value !== '' ? $value : 'NOTPROVIDED', 0, $max);
    }

    private function add(\DOMNode $parent, string $name, ?string $value = null): \DOMElement
    {
        $element = $parent->ownerDocument->createElementNS(self::NS, $name);
        if ($value !== null) {
            $element->appendChild($parent->ownerDocument->createTextNode($value));
        }
        $parent->appendChild($element);
        return $element;
    }

    /** Bank of an account: the BIC when known, otherwise "NOTPROVIDED" (IBAN-only, allowed within SEPA). */
    private function agent(\DOMElement $parent, string $bic): void
    {
        $institution = $this->add($parent, 'FinInstnId');
        if ($bic !== '') {
            $this->add($institution, 'BICFI', $bic);
            return;
        }
        $this->add($this->add($institution, 'Othr'), 'Id', 'NOTPROVIDED');
    }
}
