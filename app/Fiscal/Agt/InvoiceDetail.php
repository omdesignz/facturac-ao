<?php

namespace App\Fiscal\Agt;

use App\Fiscal\Agt\Signing\DeviceSignature;
use App\Fiscal\Agt\Signing\OpenSslJwsSigner;
use App\Fiscal\Agt\Support\CanonicalJson;
use App\Fiscal\StrictCommandJson;
use App\Models\AgtConnection;
use App\Models\LegalEntity;
use App\Models\User;
use DomainException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use JsonException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final readonly class InvoiceDetail
{
    public function __construct(
        private DeviceProducer $producer, private DeviceSignature $device,
        private OpenSslJwsSigner $signer, private CanonicalJson $json,
        private InboxDocument $documents, private TaxpayerLookup $lookup,
        private InvoiceDetailPayload $payloads, private InvoiceListingProof $listingProof,
    ) {}

    /** @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public function review(LegalEntity $company, AgtConnection $connection, User $actor, array $data): array
    {
        $review = [
            'purpose' => 'detail', 'company' => $company->legal_name, 'nif' => $company->tax_identification_number,
            'issuer' => $data['issuer'], 'number' => $data['number'],
            ...(isset($data['listing_token']) ? ['listing' => $this->listingProof->verify($company, $actor, $data), 'listingDigest' => hash('sha256', $data['listing_token'])] : []),
            'direction' => $data['issuer'] === $company->tax_identification_number ? 'EMITIDAS' : 'RECEBIDAS',
            'fingerprint' => $connection->taxpayer_key_fingerprint, 'connection' => $connection->public_id,
        ];

        return [...$review, 'signing_input' => $this->signer->signingInput($this->scope($review))];
    }

    /** @param array<string,mixed> $review
     * @return array{documentNo:string,taxRegistrationNumber:string}
     */
    private function scope(array $review): array
    {
        return ['documentNo' => $review['listing']['documentNo'] ?? $review['number'], 'taxRegistrationNumber' => $review['nif']];
    }

    /** @param array<string,mixed> $review
     * @return array<string,mixed>
     */
    public function retrieve(AgtConnection $connection, array $review, #[\SensitiveParameter] string $signature): array
    {
        $scope = $this->scope($review);
        $signed = $this->device->complete($scope, $connection->device_signing['taxpayer_public'], $signature);
        // AGT v2 names the signed field documentNo and uses invoiceNo in its wire example.
        // Both refer to the same reviewed identifier in one read-only request.
        $body = $this->json->encode([
            'schemaVersion' => '2.0', 'submissionUUID' => (string) Str::uuid(),
            'submissionTimeStamp' => now('UTC')->format('Y-m-d\TH:i:s\Z'),
            'softwareInfo' => $this->producer->software($connection), ...$scope, 'invoiceNo' => $scope['documentNo'], 'jwsSignature' => $signed,
        ]);
        try {
            $response = Http::withBasicAuth($connection->basic_auth_username, $connection->basic_auth_password)
                ->withoutRedirecting()->connectTimeout(5)->timeout(16)->acceptJson()->withBody($body, 'application/json')
                ->post(DeviceProducer::BASE.'/consultarFactura');
        } catch (ConnectionException) {
            $this->fail('A AGT não respondeu a tempo. Volte a consultar.');
        }
        if (strlen($response->body()) > 2097152) {
            $this->fail('O detalhe excede o limite de leitura. Consulte o Portal da AGT.');
        }
        if (! $response->ok()) {
            $this->fail(match ($response->status()) {
                401,403 => 'A AGT não autorizou o acesso ao detalhe deste documento.',
                429 => 'Aguarde antes de voltar a consultar a AGT.',
                default => 'Não foi possível consultar a factura (HTTP '.$response->status().').',
            }, $response->json());
        }
        try {
            StrictCommandJson::object($response->body(), 24);
            $payload = $response->json();
            $row = $this->parse($payload, $review);
        } catch (DomainException|InvalidArgumentException|HttpException|JsonException|\OverflowException) {
            $this->formatError('Não foi possível conferir o detalhe devolvido pela AGT. (D01)', $payload ?? null);
        }

        if ($review['direction'] === 'RECEBIDAS') {
            $names = $this->lookup->supplierNames([$row['supplier']]);
            if (isset($names[$row['supplier']])) {
                $row['supplierName'] = $names[$row['supplier']];
            }
        }

        return ['lists' => [$review['direction'] => ['rows' => [$row]]]];
    }

    /** Return only recognised protocol field names and types. Never copy identifiers, values or unknown keys. */
    private function formatError(string $message, mixed $payload, bool $unavailable = false): never
    {
        $fields = [];
        $sources = [$payload];
        $allowed = array_flip([
            'documentStatusResult', 'documentStatusEntryResult', 'documentStatusEntry', 'documentResultEntry', 'statusEntry', 'documentData', 'statusEntryResult', 'invoiceData',
            'documentEntry', 'documentStatusInfo', 'documentResultList', 'responseCode', 'documentStatusCode', 'documentId', 'invoiceStatus',
            'statusFEResult', 'statusResult', 'consultarFacturaResponse', 'result', 'return', 'data', 'response', 'documentResult',
            'documents', 'document', 'documentInfo', 'documentEntryResult', 'resultEntryList', 'invoice', 'documentList', 'documentDetails',
            'taxRegistrationNumber', 'issuerTaxId', 'issuerTaxID', 'supplierTaxRegistrationNumber', 'issuerTaxRegistrationNumber', 'emitterTaxRegistrationNumber',
            'customerTaxID', 'customerTaxId', 'customerTaxRegistrationNumber', 'documentNo', 'invoiceNo', 'documentType', 'documentDate', 'documentStatus',
            'validationStatus', 'documentConfirmStatus', 'customerAcceptance', 'documentStatusList', 'cancelled', 'rejectedDocumentNo', 'lines', 'taxes',
            'productDescription', 'quantity', 'taxContribution', 'creditAmount', 'debitAmount', 'unitPrice', 'sourceDocuments', 'paymentReceipt',
            'referenceList', 'paymentList', 'documentTotals', 'grossTotal', 'netTotal', 'taxPayable', 'currency', 'currencyCode', 'errorList', 'errorEntry', 'requestErrorList', 'resultCode',
        ]);
        for ($i = 0; $i < 12 && isset($sources[$i]); $i++) {
            if (! is_array($sources[$i])) {
                continue;
            }
            foreach (array_intersect_key($sources[$i], $allowed) as $key => $value) {
                if (isset($fields[$key])) {
                    $key = 'item.'.$key;
                }
                if (isset($fields[$key])) {
                    continue;
                }
                $list = is_array($value) && array_is_list($value);
                $kind = $value === '' ? 'empty' : get_debug_type($value);
                if (is_array($value)) {
                    $kind = $list ? ($value === [] ? '[]' : '[+]') : '{}';
                    if ($key === 'documentStatusList' && $list && $value !== []) {
                        $item = $value[0];
                        $kind = '['.($item === '' ? 'empty' : get_debug_type($item)).(count($value) > 1 ? '+' : '').']';
                    }
                }
                $fields[$key] = $key.':'.$kind;
                if (is_array($value) && $value !== []) {
                    $sources[] = $list ? $value[0] : $value;
                }
            }
        }
        throw ValidationException::withMessages(['approval' => $message, ...($fields ? ['format' => implode(', ', $fields)] : []),
            ...($unavailable ? ['detail' => 'unavailable'] : [])]);
    }

    private function fail(string $message, mixed $payload = null): never
    {
        foreach (['errorList.0.idError', 'errorList.0.errorCode', 'errorEntry.idError', 'requestErrorList.0.idError', 'idError', 'errorCode', 'error.idError'] as $path) {
            $code = data_get($payload, $path);
            if (is_string($code) && preg_match('/\AE[0-9]{1,5}\z/', $code)) {
                $message = match ($code) {
                    'E93' => 'A consulta de detalhe da AGT não encontrou este número. Confira a referência no original.',
                    'E94' => 'A AGT não associou este documento à empresa.',
                    default => $message,
                };
                $message .= ' Código '.$code.'.';
                if ($code === 'E93') {
                    throw ValidationException::withMessages(['approval' => $message, 'detail' => 'not_found']);
                }
                break;
            }
        }
        throw ValidationException::withMessages(['approval' => $message]);
    }

    /**
     * @param  array<string,mixed>  $payload
     * @param  array<string,mixed>  $review
     */
    private function noDetail(array $payload, array $review): never
    {
        $message = isset($review['listing'])
            ? 'A AGT não devolveu o detalhe desta factura. Os totais da consulta por período continuam disponíveis.'
            : 'A AGT não devolveu o detalhe desta factura. Consulte o resumo em Por período.';

        $this->formatError($message.' (D05)', $payload, unavailable: true);
    }

    /** The caller NIF on the envelope is never evidence of the seller or buyer.
     * @param  array<string,mixed>  $payload
     * @param  array<string,mixed>  $review
     * @return array<string,mixed>
     */
    private function parse(array $payload, array $review): array
    {
        $result = $payload;
        $parents = [];
        $nested = false;
        $containers = ['statusFEResult', 'statusResult', 'consultarFacturaResponse', 'result', 'return', 'data', 'response', 'documentResult', 'documentEntryResult',
            'documentStatusResult', 'documentStatusEntry', 'documentStatusEntryResult', 'statusEntryResult', 'documentResultEntry', 'statusEntry'];
        for ($i = 0; $i < 5; $i++) {
            $this->checkErrors($result);
            if ($this->payloads->emptyDocument($result)) {
                if ($i === 4 || array_intersect_key($result, array_flip($containers))) {
                    throw new DomainException;
                }
                $echo = $this->consistent([...$parents, $result], ['documentNo', 'invoiceNo']);
                if ($echo !== null && ! in_array($echo, [$review['number'], substr($review['number'], 3)], true)) {
                    $this->formatError('O número devolvido pela AGT não corresponde ao documento pedido. (D04)', $payload);
                }
                $child = $this->payloads->nested($result);
                if ($child === null) {
                    $this->noDetail($payload, $review);
                }
                $parents[] = $this->payloads->status($result);
                $nested = true;
                $result = $child;

                continue;
            }
            $parents[] = $result;
            $wrappers = array_intersect_key($result, array_flip($containers));
            if (! $wrappers) {
                break;
            }
            if ($i === 4 || count($wrappers) !== 1 || ! is_array($child = reset($wrappers)) || array_is_list($child)
                || isset($result['documents']) || isset($result['document']) || isset($result['documentInfo'])) {
                throw new DomainException;
            }
            $result = $child;
        }

        if ($nested && ! isset($result['documentDate']) && ! isset($result['documents']) && ! isset($result['document']) && ! isset($result['documentInfo'])) {
            $this->noDetail($payload, $review);
        }
        $encoded = is_string($result['document'] ?? null);
        if ($nested && ! $encoded && ! isset($result['documentDate'])) {
            $parents[array_key_last($parents)] = $this->payloads->status($result);
        }
        if ($encoded) {
            if (isset($result['documents']) || isset($result['documentInfo'])) {
                throw new DomainException;
            }
            $decoded = $this->payloads->decode($result['document']);
            $payload = [...$result, 'document' => $decoded];
            array_pop($parents);
            try {
                $parents[] = $this->payloads->status($result);
                foreach ($this->payloads->statuses($result) as $record) {
                    $this->checkErrors($record);
                    $parents[] = $record;
                }
            } catch (DomainException) {
                $this->formatError('O estado comunicado pela AGT não permite confirmar este documento. (D09)', $payload);
            }
            if (isset($decoded['documents'])) {
                $this->checkErrors($decoded);
                if (isset($decoded['document']) || isset($decoded['documentInfo']) || isset($decoded['documentEntryResult'])) {
                    throw new DomainException;
                }
                $parents[] = $decoded;
                if (isset($decoded['taxRegistrationNumber'])) {
                    $parents[] = ['issuerTaxRegistrationNumber' => $decoded['taxRegistrationNumber']];
                }
                $result = $decoded;
            } else {
                $result = ['document' => $decoded];
            }
        }
        $documents = $result['documents'] ?? $result['document'] ?? $result['documentInfo'] ?? $result;
        if (is_array($documents) && ! array_is_list($documents)) {
            $documents = [$documents];
        }
        if (! is_array($documents) || count($documents) < 1 || count($documents) > 2
            || count(array_intersect_key($result, array_flip(['documents', 'document', 'documentInfo']))) > 1) {
            $this->formatError('A AGT não devolveu um detalhe reconhecível. (D02)', $payload);
        }
        $parts = [];
        $cancelled = false;
        foreach ($documents as $document) {
            if (! is_array($document) || array_is_list($document)) {
                throw new DomainException;
            }
            $info = $document['documentInfo'] ?? $document['documentEntryResult'] ?? $document;
            if (isset($document['documentInfo'], $document['documentEntryResult'])) {
                throw new DomainException;
            }
            if (! is_array($info)) {
                throw new DomainException;
            }
            $this->checkErrors($document);
            $this->checkErrors($info);
            $sources = [...$parents, $document, $info];
            $received = $review['direction'] === 'RECEBIDAS';
            $type = substr($review['number'], 0, 2);
            $issuer = $this->consistent($sources, ['supplierTaxRegistrationNumber', 'issuerTaxRegistrationNumber', 'issuerTaxId', 'issuerTaxID', 'emitterTaxRegistrationNumber']);
            $buyer = $this->consistent($sources, ['customerTaxID', 'customerTaxId', 'customerTaxRegistrationNumber']);
            $direct = $this->consistent([$document, $info], ['taxRegistrationNumber']);
            foreach ($parents as $outer) {
                if (isset($outer['taxRegistrationNumber']) && ! in_array($outer['taxRegistrationNumber'], [$review['nif'], $review['issuer']], true)) {
                    throw new DomainException;
                }
            }
            $listed = ($encoded || $nested) && $received && $issuer === null && $direct === null && count($documents) === 1;
            if ($listed && ! isset($review['listing'])) {
                $this->formatError('A AGT não indicou o NIF do emitente no detalhe. Em Por período, consulte a factura e escolha Consultar detalhe. (D10)', $payload);
            }
            if (($received && $buyer !== $review['nif']) || (! $listed && ($issuer ?? $direct) !== $review['issuer'])
                || ($direct !== null && $direct !== $review['issuer'])
                || ($listed && $this->consistent([$document, $info], ['customerTaxID', 'customerTaxId', 'customerTaxRegistrationNumber']) !== $review['nif'])) {
                $this->formatError('Não foi possível confirmar o emitente e a empresa neste documento. Confira o NIF. (D03)', $payload);
            }
            $number = $this->consistent([$document, $info], ['documentNo', 'invoiceNo']);
            $outerNumber = $this->consistent($parents, ['documentNo', 'invoiceNo']);
            $allowed = [$review['number'], substr($review['number'], 3)];
            if (! $encoded && ! $nested && $number === null) {
                $number = $outerNumber;
            }
            $bare = ($review['listing']['documentNo'] ?? $review['number']) !== $review['number'];
            if (! in_array($number, $allowed, true) || ($outerNumber !== null && ! in_array($outerNumber, $allowed, true))
                || ($bare && $number !== $review['number'] && ($info['documentType'] ?? null) !== $type)
                || ($this->consistent($sources, ['documentType']) ?? $type) !== $type
                || ($listed && ($info['documentType'] ?? null) !== $type)) {
                $this->formatError('O número devolvido pela AGT não corresponde ao documento pedido. (D04)', $payload);
            }
            $status = $this->consistent([$document, $info], ['documentStatus']);
            $outerStatus = $this->consistent($parents, ['documentStatus']);
            if ($outerStatus !== null && $status !== null && $status !== $outerStatus && ! in_array('A', [$outerStatus, $status], true)) {
                throw new DomainException;
            }
            $status ??= $outerStatus;
            $void = $status === 'A' || (count($documents) === 1 && $outerStatus === 'A');
            foreach ($sources as $source) {
                if (isset($source['cancelled']) && ! is_bool($source['cancelled'])) {
                    throw new DomainException;
                }
                if (($source['cancelled'] ?? false) && (count($documents) === 1 || $source === $document || $source === $info)) {
                    $void = true;
                }
            }
            if ($void) {
                if ($cancelled) {
                    throw new DomainException;
                }
                $cancelled = true;
                if (count($documents) > 1) {
                    continue;
                }
            }

            $acceptance = $this->consistent($sources, ['customerAcceptance', 'documentConfirmStatus']);
            $valid = $this->consistent($sources, ['validationStatus']);
            if (! in_array($valid, [null, 'V', 'P'], true) || $parts !== []) {
                throw new DomainException;
            }
            $entry = [
                ...$info, 'documentNo' => $number, 'documentType' => $type, 'documentStatus' => $status, 'taxRegistrationNumber' => $review['issuer'],
                'customerTaxID' => $buyer, 'customerAcceptance' => $acceptance,
                'referenceList' => $this->related($sources, 'referenceList'),
                'paymentList' => $this->related($sources, 'paymentList'),
            ];
            try {
                $row = $this->documents->row(['start' => '2000-01-01', 'end' => now('Africa/Luanda')->toDateString(), 'nif' => $review['nif']],
                    ['documentEntryResult' => $entry], $review['direction']);
            } catch (DomainException|InvalidArgumentException|\OverflowException) {
                $this->formatError('Não foi possível verificar a data, a moeda ou os totais deste documento. (D13)', $payload);
            }
            if ($listed) {
                $facts = $review['listing'];
                foreach (['date', 'currency', 'net', 'tax', 'gross'] as $field) {
                    if ($row[$field] === null || $row[$field] !== $facts[$field]) {
                        $this->formatError('Os valores ou a data não coincidem com a consulta por período. Volte a consultar a AGT. (D11)', $payload);
                    }
                }
                if ($facts['status'] === 'A') {
                    $cancelled = true;
                } elseif ($facts['status'] === 'C' && $row['status'] === 'N') {
                    $this->formatError('O estado da factura mudou. Volte a consultar por período. (D14)', $payload);
                }
                if ($facts['acceptance'] === 'R' || $row['acceptance'] === null) {
                    $row['acceptance'] = $facts['acceptance'];
                }
                $valid ??= $facts['validation'] ?? null;
            }
            try {
                $lines = $this->lines($info['lines'] ?? []);
            } catch (DomainException|InvalidArgumentException|\OverflowException) {
                $this->formatError('Não foi possível conferir as linhas ou os impostos da factura. (D12)', $payload);
            }
            $parts = [...$row, 'validation' => $valid, 'lines' => $lines,
                'buyer' => $buyer, 'buyerName' => $this->text($info['companyName'] ?? $info['customerName'] ?? null, 200)];
        }
        if ($parts === [] || (count($documents) > 1 && ! $cancelled)) {
            throw new DomainException;
        }
        if ($cancelled) {
            $parts['status'] = 'A';
        }

        return $parts;
    }

    /**
     * @param  list<array<string,mixed>>  $sources
     * @return list<string>|null
     */
    private function related(array $sources, string $key): ?array
    {
        $result = null;
        foreach ($sources as $source) {
            if (! isset($source[$key])) {
                continue;
            }
            $numbers = $this->documents->links($source[$key]);
            sort($numbers);
            if ($result !== null && $result !== $numbers) {
                throw new DomainException;
            }
            $result = $numbers;
        }

        return $result;
    }

    /** @param array<string,mixed> $part */
    private function checkErrors(array $part): void
    {
        if (! in_array($part['resultCode'] ?? 0, [0, 1, '0', '1'], true) || isset($part['errorCode']) || ($part['success'] ?? true) === false) {
            $this->fail('A AGT indicou um erro na consulta.', $part);
        }
        foreach (['errorList', 'requestErrorList', 'errorEntry', 'fault', 'Fault', 'error', 'Error', 'errors'] as $field) {
            if (! in_array($part[$field] ?? [], [[], [''], ''], true)) {
                $this->fail('A AGT indicou um erro na consulta.', $part);
            }
        }
    }

    /** @param list<array<string,mixed>> $sources
     * @param  list<string>  $keys
     */
    private function consistent(array $sources, array $keys): ?string
    {
        $value = null;
        foreach ($sources as $source) {
            foreach ($keys as $key) {
                if (! isset($source[$key]) || $source[$key] === '') {
                    continue;
                }
                $current = $source[$key];
                if (! is_string($current) || mb_strlen($current) > 60 || ($value !== null && $value !== $current)) {
                    throw new DomainException;
                }
                $value = $current;
            }
        }

        return $value;
    }

    private function text(mixed $value, int $limit): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_string($value) || mb_strlen($value) > $limit || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', $value)) {
            throw new DomainException;
        }

        return $value;
    }

    private function decimal(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (! is_scalar($value) || is_bool($value) || ! preg_match('/\A\d{1,15}(?:\.\d{1,9})?\z/', (string) $value)) {
            throw new DomainException;
        }

        return (string) $value;
    }

    /** @return list<array<string,mixed>> */
    private function lines(mixed $lines): array
    {
        if (! is_array($lines) || ! array_is_list($lines) || count($lines) > 1000) {
            throw new DomainException;
        }
        $result = [];
        foreach ($lines as $line) {
            if (! is_array($line) || array_is_list($line)) {
                throw new DomainException;
            }
            $taxes = $line['taxes'] ?? [];
            if (! is_array($taxes) || ! array_is_list($taxes) || count($taxes) > 24) {
                throw new DomainException;
            }
            $charges = [];
            foreach ($taxes as $tax) {
                if (! is_array($tax)) {
                    throw new DomainException;
                }
                $charges[] = ['type' => $this->text($tax['taxType'] ?? null, 16), 'code' => $this->text($tax['taxCode'] ?? null, 16),
                    'rate' => $this->decimal($tax['taxPercentage'] ?? null), 'exemption' => $this->text($tax['taxExemptionCode'] ?? null, 32),
                    'amount' => isset($tax['taxContribution']) ? $this->documents->amount($tax['taxContribution']) : null];
            }
            $amount = $line['creditAmount'] ?? $line['debitAmount'] ?? null;
            $result[] = ['description' => $this->text($line['productDescription'] ?? $line['description'] ?? null, 1024),
                'code' => $this->text($line['productCode'] ?? null, 100), 'quantity' => $this->decimal($line['quantity'] ?? null),
                'unit' => $this->text($line['unitOfMeasure'] ?? null, 50), 'price' => $this->decimal($line['unitPrice'] ?? null),
                'net' => $amount !== null ? $this->documents->amount($amount) : null, 'taxes' => $charges,
                'reference' => $this->text(data_get($line, 'referenceInfo.reference'), 60)];
        }

        return $result;
    }
}
