<?php

namespace App\Fiscal\Agt;

use App\AgtEnvironment;
use App\Fiscal\Agt\Signing\DeviceSignature;
use App\Fiscal\Agt\Signing\OpenSslJwsSigner;
use App\Fiscal\Agt\Support\CanonicalJson;
use App\Fiscal\Calculation\FiscalCalculator;
use App\Fiscal\StrictCommandJson;
use App\FiscalDocumentStatus;
use App\Models\AgtConnection;
use App\Models\FiscalDocument;
use App\Models\LegalEntity;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final readonly class InvoiceInbox
{
    private const SIZE = 10;

    public function __construct(private DeviceProducer $producer, private DeviceSignature $device, private OpenSslJwsSigner $signer, private CanonicalJson $json, private FiscalCalculator $calculator, private TaxpayerLookup $lookup) {}

    public function connection(LegalEntity $company): AgtConnection
    {
        abort_unless(DeviceProducer::enabled(), 403);
        $connection = $company->agtConnections()->where('workspace_id', $company->workspace_id)
            ->where('environment', AgtEnvironment::Production)->whereNotNull('device_signing')->where('schema_version', '2.0')->sole();
        $this->producer->assertBound($connection, $company);

        return $connection;
    }

    /** @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public function review(LegalEntity $company, AgtConnection $connection, array $data): array
    {
        if (CarbonImmutable::parse($data['start'], 'Africa/Luanda')->addDays(30)->toDateString() < $data['end']) {
            throw ValidationException::withMessages(['approval' => 'Escolha até 31 dias de cada vez.']);
        }
        $review = ['purpose' => 'inbox', 'company' => $company->legal_name, 'nif' => $company->tax_identification_number,
            'direction' => $data['direction'], 'start' => $data['start'], 'end' => $data['end'], 'page' => (int) $data['page'],
            'fingerprint' => $connection->taxpayer_key_fingerprint, 'connection' => $connection->public_id];

        return [...$review, 'signing_input' => $this->signer->signingInput($this->scope($review))];
    }

    /** AGT names the signed index requestedPage and the wire parameter page.
     * @param  array<string,mixed>  $review
     * @return array<string,int|string>
     */
    private function scope(array $review): array
    {
        return ['taxRegistrationNumber' => $review['nif'], 'queryStartDate' => $review['start'], 'queryEndDate' => $review['end'], 'requestedPage' => $review['page']];
    }

    /** @param array<string,mixed> $review
     * @return array<string,mixed>
     */
    public function retrieve(LegalEntity $company, AgtConnection $connection, array $review, #[\SensitiveParameter] string $signature): array
    {
        $signed = $this->device->complete($this->scope($review), $connection->device_signing['taxpayer_public'], $signature);
        $directions = $review['direction'] === 'BOTH' ? ['EMITIDAS', 'RECEBIDAS'] : [$review['direction']];
        $result = ['start' => $review['start'], 'end' => $review['end'], 'page' => $review['page'], 'lists' => []];
        foreach ($directions as $direction) {
            try {
                $result['lists'][$direction] = $this->fetch($connection, $review, $direction, $signed);
            } catch (ConnectionException) {
                $result['lists'][$direction] = ['error' => 'A AGT não respondeu a tempo. Volte a consultar.'];
            } catch (DomainException|HttpException|\InvalidArgumentException|\JsonException) {
                $result['lists'][$direction] = ['error' => 'Resposta incompleta ou incompatível com a consulta. Não foi possível comparar.'];
            }
        }
        if (isset($result['lists']['RECEBIDAS']['rows'])) {
            $received = $result['lists']['RECEBIDAS']['rows'];
            $names = $this->lookup->supplierNames(array_column($received, 'supplier'));
            foreach ($received as $index => $row) {
                if (isset($names[$row['supplier']])) {
                    $result['lists']['RECEBIDAS']['rows'][$index]['supplierName'] = $names[$row['supplier']];
                }
            }
        }
        if (isset($result['lists']['EMITIDAS']['rows'])) {
            $local = $company->fiscalDocuments()->where('workspace_id', $company->workspace_id)
                ->where('environment', AgtEnvironment::Production)->whereNotNull('document_no')->where('status', '!=', FiscalDocumentStatus::Draft)
                ->whereDate('document_date', '>=', $review['start'])->whereDate('document_date', '<=', $review['end'])
                ->orderBy('id')->limit(5001)->get(['document_no', 'document_date', 'document_type', 'currency_code', 'gross_total_minor', 'tax_payable_minor', 'net_total_minor', 'agt_document_status']);
            $result['local'] = $local->count() > 5000 ? null : $local->map(fn (FiscalDocument $doc): array => [
                'number' => $doc->document_no, 'date' => $doc->document_date->toDateString(), 'type' => $doc->document_type->value,
                'currency' => $doc->currency_code, 'gross' => $doc->gross_total_minor, 'tax' => $doc->tax_payable_minor, 'net' => $doc->net_total_minor,
                'supplier' => $company->tax_identification_number, 'status' => $doc->agt_document_status,
            ])->all();
        }

        return $result;
    }

    /** @param array<string,mixed> $review
     * @return array<string,mixed>
     */
    private function fetch(AgtConnection $connection, array $review, string $direction, #[\SensitiveParameter] string $signed): array
    {
        $body = $this->json->encode(['schemaVersion' => '2.0', 'submissionGUID' => (string) Str::uuid(),
            'submissionTimeStamp' => now('UTC')->format('Y-m-d\TH:i:s\Z'), 'softwareInfo' => $this->producer->software($connection),
            'taxRegistrationNumber' => $review['nif'], 'queryStartDate' => $review['start'], 'queryEndDate' => $review['end'],
            'jwsSignature' => $signed, 'tipoListagem' => $direction, 'page' => $review['page'], 'size' => self::SIZE]);
        $response = Http::withBasicAuth($connection->basic_auth_username, $connection->basic_auth_password)
            ->withoutRedirecting()->connectTimeout(5)->timeout(14)->acceptJson()->withBody($body, 'application/json')
            ->post(DeviceProducer::BASE.'/listarFacturas');
        if (strlen($response->body()) > 1048576) {
            throw new DomainException;
        }
        if (! $response->ok()) {
            return ['error' => match ($response->status()) {
                401,403 => 'A AGT recusou o acesso ao serviço de listagem.',
                429 => 'Aguarde antes de voltar a consultar a AGT.',
                default => 'A AGT não concluiu a consulta (HTTP '.$response->status().').',
            }.$this->errorCode($response->json())];
        }
        try {
            StrictCommandJson::object($response->body(), 20);
        } catch (HttpException|\JsonException) {
            return ['error' => 'A AGT não devolveu uma lista JSON válida (L01).'];
        }
        $payload = $response->json();
        $list = $payload;
        $count = null;
        $rows = null;
        $total = null;
        for ($level = 0; $level < 6; $level++) {
            $entry = $list;
            if (! in_array($entry['resultCode'] ?? 0, [0, 1, '0', '1'], true)
                || isset($entry['errorCode']) || ! in_array($entry['errorList'] ?? [], [[], ['']], true) || ! empty($entry['errorEntry'])
                || ! in_array($entry['requestErrorList'] ?? [], [[], ['']], true) || ! empty($entry['errors'])) {
                return ['error' => 'A AGT devolveu um erro na consulta.'.$this->errorCode($entry)];
            }
            if (($entry['taxRegistrationNumber'] ?? $review['nif']) !== $review['nif'] || ($entry['tipoListagem'] ?? $direction) !== $direction
                || ! in_array($entry['page'] ?? $review['page'], [$review['page'], (string) $review['page']], true)
                || ($entry['queryStartDate'] ?? $review['start']) !== $review['start'] || ($entry['queryEndDate'] ?? $review['end']) !== $review['end']) {
                return ['error' => 'A empresa, o período, o tipo ou a página não correspondem à consulta (L03).'];
            }
            if (! empty($entry['fault']) || ! empty($entry['Fault']) || ! empty($entry['error']) || ! empty($entry['Error']) || ($entry['success'] ?? true) === false) {
                return ['error' => 'O serviço de listagem da AGT sinalizou um erro.'.$this->errorCode($entry).' (L08 · '.$this->shape($entry).').'];
            }
            foreach ($entry as $key => $field) {
                if (! is_string($key)) {
                    continue;
                }
                $name = strtolower(str_replace('_', '', $key));
                if ($name === 'documentresultcount') {
                    if ((! is_int($field) && ! is_string($field)) || ! preg_match('/^\d{1,8}$/D', (string) $field) || ($count !== null && $count !== (int) $field)) {
                        return ['error' => 'A contagem devolvida pela AGT não é válida (L04 · '.$this->shape($payload).').'];
                    }
                    $count = (int) $field;
                }
            }
            if (isset($entry['paginator']['totalElementos'])) {
                $elements = $entry['paginator']['totalElementos'];
                if ((! is_int($elements) && ! is_string($elements)) || ! preg_match('/^\d{1,8}$/D', (string) $elements) || ($total !== null && $total !== (int) $elements)) {
                    return ['error' => 'Paginação inválida na resposta da AGT (L09).'];
                }
                $total = (int) $elements;
            }
            $child = null;
            foreach ($entry as $key => $field) {
                if (! is_string($key) || ! is_array($field)) {
                    continue;
                }
                $name = strtolower(str_replace('_', '', $key));
                if (array_is_list($field) && in_array($name, ['documentresultlist', 'documentlistresult', 'resultentrylist'], true)) {
                    if ($rows !== null) {
                        return ['error' => 'A AGT devolveu listas ambíguas (L05).'];
                    }
                    $rows = $field;
                } elseif (! array_is_list($field) && in_array($name, ['statusresult', 'documentlistresult', 'documentresultlist', 'listarfacturasresponse', 'response', 'result', 'return', 'data'], true)) {
                    if ($child !== null) {
                        return ['error' => 'A AGT devolveu mais de uma resposta (L02).'];
                    }
                    $child = $field;
                }
            }
            if ($child === null) {
                break;
            }
            $list = $child;
        }
        if ($count === null) {
            return ['error' => 'A AGT não indicou uma contagem válida (L04 · '.$this->shape($payload).').'];
        }
        if ($count === 0 && $rows === null && empty($list['documentResultList'])) {
            $rows = [];
        }
        if (! is_array($rows) || count($rows) > self::SIZE || count($rows) > $count || ($count > 0 && $rows === [])) {
            return ['error' => 'Lista incompleta para a contagem indicada (L05 · '.$this->shape($payload).').'];
        }
        if ($total !== null) {
            if (($count !== $total && $count !== count($rows)) || count($rows) !== min(self::SIZE, $total - $review['page'] * self::SIZE)) {
                return ['error' => 'A paginação não corresponde à lista da AGT (L09).'];
            }
            $count = $total;
        }
        $result = [];
        foreach ($rows as $item) {
            if (! is_array($item)) {
                return ['error' => 'A AGT devolveu um registo ilegível (L06).'];
            }
            try {
                $result[] = $this->row($review, $item, $direction);
            } catch (DomainException|\InvalidArgumentException) {
                $info = $item['documentEntryResult'] ?? $item['documentInfo'] ?? $item;

                return ['error' => 'Não foi possível verificar um documento (L07 · '.$this->shape($info).').'];
            }
        }

        return ['rows' => $result, 'total' => $count, 'more' => ($review['page'] * self::SIZE + count($rows)) < $count];
    }

    /** Show protocol structure only. Never copy values, free text, identifiers or raw error descriptions. */
    private function shape(mixed $value, int $depth = 0): string
    {
        if (! is_array($value)) {
            return get_debug_type($value);
        }
        if (array_is_list($value)) {
            return $value === [] ? '[]' : '['.($depth < 3 ? $this->shape($value[0], $depth + 1) : '…').']';
        }
        $parts = [];
        foreach (array_slice($value, 0, 18, true) as $key => $item) {
            $label = is_string($key) && preg_match('/^[a-zA-Z_]{1,48}$/D', $key)
                && preg_match('/doc|result|fact|total|list|detail|request|error|erro|code|codig|page|size|pagin|supplier|tax|invoice|status|estado|regist|mensag|message|warning|response|respost|return|data|content|fault|success|count|number|record|quantity|quant|object|body|output|item|entry|accept|refer|payment|gross|net|description|descri|^id$|^type$|^value$|^info$|^detail$|^payload$/i', $key) ? $key : '?';
            $parts[] = $label.':'.($depth < 3 ? $this->shape($item, $depth + 1) : get_debug_type($item));
        }

        return substr(implode(', ', $parts), 0, 440);
    }

    private function errorCode(mixed $payload): string
    {
        foreach (['errorList.0.errorCode', 'errorList.errorCode', 'errorCode', 'error.code', 'fault.code', 'code', 'requestErrorList.0.errorCode', 'requestErrorList.0.idError', 'requestErrorList.0'] as $path) {
            $code = data_get($payload, $path);
            if (is_string($code) && preg_match('/^E[0-9]{1,5}$/D', $code)) {
                return ' Código '.$code.'.';
            }
        }

        return '';
    }

    /** @param array<string,mixed> $review
     * @param  array<string,mixed>  $entry
     * @return array<string,mixed>
     */
    private function row(array $review, array $entry, string $direction): array
    {
        $production = array_key_exists('documentEntryResult', $entry);
        $rejected = in_array('R', [$entry['customerAcceptance'] ?? null, $entry['documentConfirmStatus'] ?? null], true);
        $document = $entry;
        if ($production) {
            $document = $entry['documentEntryResult'];
            if (is_array($document) && array_is_list($document) && count($document) === 1) {
                $document = $document[0];
            }
            if (! is_array($document) || array_is_list($document) || isset($entry['documentInfo'])) {
                throw new DomainException;
            }
            $entry = $document + $entry;
        }
        $info = $document['documentInfo'] ?? $document;
        if (! is_array($info)) {
            throw new DomainException;
        }
        $supplier = $this->supplier($document, $production, $direction, $review['nif']);
        $number = $info['documentNo'] ?? null;
        $date = $info['documentDate'] ?? null;
        $type = $info['documentType'] ?? null;
        $totals = $info['documentTotals'] ?? ($production ? $info : null);
        $currency = $totals['currency']['currencyCode'] ?? $totals['currencyCode'] ?? 'AOA';
        $status = $info['documentStatus'] ?? null;
        $acceptance = $entry['customerAcceptance'] ?? $info['customerAcceptance'] ?? null;
        if ($rejected || in_array('R', [
            $entry['documentConfirmStatus'] ?? null, $info['documentConfirmStatus'] ?? null,
            $entry['customerAcceptance'] ?? null, $info['customerAcceptance'] ?? null,
        ], true)) {
            $acceptance = 'R';
        }
        if ($production && $acceptance === '') {
            $acceptance = null;
        }
        $summary = $production && ($supplier === '' || ! isset($totals['grossTotal'], $totals['netTotal'], $totals['taxPayable']) || ! in_array($status, ['N', 'C'], true));
        if (! is_string($type) || ! preg_match('/^[A-Z]{2}$/D', $type) || ! is_string($number) || (! str_starts_with($number, $type.' ') && ! ($production && preg_match('/^[A-Za-z0-9._-]+\/[0-9]+$/D', $number))) || mb_strlen($number) > 60
            || ! is_string($date) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) || ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4)) || $date < $review['start'] || $date > $review['end']
            || ! is_array($totals) || ! is_string($currency) || ! preg_match('/^[A-Z]{3}$/D', $currency)
            || ! in_array($acceptance, [null, 'N', 'V', 'R'], true) || (! $summary && ! in_array($status, ['N', 'C'], true))) {
            throw new DomainException;
        }

        if ((! $summary && ! isset($totals['netTotal'], $totals['grossTotal'], $totals['taxPayable']))
            || ($summary && ! isset($totals['netTotal']) && ! isset($totals['grossTotal']))) {
            throw new DomainException;
        }

        return [
            'summary' => $summary, 'supplier' => $supplier, 'number' => $number, 'date' => $date, 'type' => $type, 'currency' => $currency,
            'gross' => isset($totals['grossTotal']) ? $this->amount($totals['grossTotal']) : null,
            'tax' => isset($totals['taxPayable']) ? $this->amount($totals['taxPayable']) : null,
            'net' => isset($totals['netTotal']) ? $this->amount($totals['netTotal']) : null,
            'status' => in_array($status, ['N', 'C'], true) ? $status : null, 'acceptance' => $acceptance,
            'payments' => $this->links($entry['paymentList'] ?? []), 'references' => $this->links($entry['referenceList'] ?? [])];
    }

    /**
     * Only the production document entry uses taxRegistrationNumber for the issuer.
     * The same field on the search envelope identifies the querying company.
     *
     * @param  array<string,mixed>  $document
     */
    private function supplier(array $document, bool $production, string $direction, string $nif): string
    {
        $received = $direction === 'RECEBIDAS';
        $sources = isset($document['documentInfo']) ? [$document, $document['documentInfo']] : [$document];
        $buyer = false;
        $candidates = [];
        foreach ($sources as $source) {
            foreach (['customerTaxId', 'customerTaxID'] as $field) {
                if ($received && isset($source[$field])) {
                    if ($source[$field] !== $nif) {
                        throw new DomainException;
                    }
                    $buyer = true;
                }
            }
            $candidates[] = $source['supplierTaxRegistrationNumber'] ?? '';
            $candidates[] = $source['issuerTaxRegistrationNumber'] ?? '';
        }
        if ($production && (! $received || $buyer)) {
            $candidates[] = $document['taxRegistrationNumber'] ?? '';
        }

        $supplier = '';
        foreach ($candidates as $value) {
            if ($value === '') {
                continue;
            }
            if (! is_string($value) || ! preg_match('/^[A-Za-z0-9]{1,15}$/D', $value) || ($supplier !== '' && $supplier !== $value)) {
                throw new DomainException;
            }
            $supplier = $value;
        }
        if ((! $received && $supplier !== $nif) || (! $production && $supplier === '')) {
            throw new DomainException;
        }

        return $supplier;
    }

    private function amount(mixed $amount): int
    {
        if (! is_int($amount) && ! is_float($amount) && ! is_string($amount)) {
            throw new DomainException;
        }
        if (is_float($amount) && (! is_finite($amount) || $amount > 9999999999999.99 || round($amount, 2) !== $amount)) {
            throw new DomainException;
        }
        $minor = $this->calculator->parseDecimal(is_float($amount) ? number_format($amount, 2, '.', '') : (string) $amount, 2);
        if ($minor > 9007199254740991) {
            throw new DomainException;
        }

        return $minor;
    }

    /** @return list<string> */
    private function links(mixed $links): array
    {
        if ($links === ['']) {
            return [];
        }
        if (! is_array($links) || ! array_is_list($links)) {
            throw new DomainException;
        }
        $result = [];
        foreach ($links as $link) {
            $number = is_string($link) ? $link : data_get($link, 'documentNo');
            if (is_string($number) && mb_strlen($number) <= 60) {
                $result[] = $number;
            }
        }

        return $result;
    }
}
