<?php

namespace App\Fiscal\Agt;

use App\Fiscal\StrictCommandJson;
use DomainException;
use Illuminate\Validation\ValidationException;
use JsonException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class InvoiceDetailPayload
{
    /** @param array<string,mixed> $source */
    public function emptyDocument(array $source): bool
    {
        return array_key_exists('document', $source) && ($source['document'] === null ||
            (is_string($source['document']) && in_array($this->clean($source['document']), ['', 'null'], true)));
    }

    /** In some response envelopes the single-document slot is empty.
     * Only consider an unambiguous entry. Identity, errors and totals
     * must still pass the ordinary detail checks.
     *
     * @param  array<string,mixed>  $source
     * @return array<string,mixed>|null
     */
    public function nested(array $source): ?array
    {
        if (isset($source['documents']) || isset($source['documentInfo'])) {
            throw new DomainException;
        }
        $list = $source['documentStatusList'] ?? [];
        if (! is_array($list) || ! array_is_list($list) || $list === [] || $list === ['']) {
            return null;
        }
        if (count($list) === 2 && is_array($list[0]) && is_array($list[1]) && isset($list[0]['documentDate'], $list[1]['documentDate'])) {
            return ['documents' => $list];
        }
        if (count($list) !== 1) {
            return null;
        }
        $item = $list[0];
        if (is_string($item) && strlen($item) > 4) {
            return ['document' => $item];
        }
        if (! is_array($item) || array_is_list($item)) {
            return null;
        }

        return $item;
    }

    /** Decode only the document field of a successful consultarFactura response.
     * Never follow a URL, interpret markup, deserialize PHP or return the raw text.
     *
     * @return array<mixed>
     */
    public function decode(#[\SensitiveParameter] string $text): array
    {
        $text = $this->clean($text);
        if ($text === '' || $text === 'null') {
            throw ValidationException::withMessages(['approval' => 'A AGT devolveu o documento vazio. Consulte o resumo em Por período. (D05)']);
        }

        try {
            if ($text[0] === '"') {
                $text = $this->clean(json_decode($text, true, 2, JSON_THROW_ON_ERROR));
            }
            if (preg_match('~\A[A-Za-z0-9+/_-]+=*\z~D', $text)) {
                $encoded = strtr($text, '-_', '+/');
                $bytes = base64_decode($encoded, true);
                if (is_string($bytes) && rtrim(base64_encode($bytes), '=') === rtrim($encoded, '=')) {
                    $text = $this->clean($bytes);
                }
            }
            if (! str_starts_with($text, '{') && ! str_starts_with($text, '[')) {
                $code = str_starts_with($text, '<') ? 'D06' : 'D07';
                throw ValidationException::withMessages(['approval' => "A AGT devolveu o detalhe num formato não suportado. Consulte o resumo em Por período. ($code)"]);
            }
            $data = json_decode($text, true, 24, JSON_THROW_ON_ERROR);
            StrictCommandJson::object('{"document":'.$text.'}', 25);
        } catch (HttpException|JsonException) {
            throw ValidationException::withMessages(['approval' => 'O detalhe da AGT contém dados incompletos ou repetidos. Consulte novamente. (D08)']);
        }
        if (! is_array($data) || $data === []) {
            throw new DomainException;
        }

        return $data;
    }

    private function clean(#[\SensitiveParameter] string $text): string
    {
        $text = trim($text, " \n\r\t");

        return str_starts_with($text, "\xEF\xBB\xBF") ? ltrim(substr($text, 3), " \n\r\t") : $text;
    }

    /** In text responses documentStatus may denote AGT validation, separately
     * from the N/C/A fiscal status in the encoded document.
     *
     * @param  array<string,mixed>  $source
     * @return array<string,mixed>
     */
    public function status(array $source): array
    {
        $status = $source['documentStatus'] ?? null;
        if (in_array($status, ['V', 'P'], true)) {
            if (isset($source['validationStatus']) && ! in_array($source['validationStatus'], [$status, ''], true)) {
                throw new DomainException;
            }
            $source['validationStatus'] = $status;
            unset($source['documentStatus']);
        } elseif (! in_array($status, [null, '', 'N', 'C', 'A'], true)) {
            throw new DomainException;
        }

        return $source;
    }

    /**
     * @param  array<string,mixed>  $source
     * @return list<array<string,mixed>>
     */
    public function statuses(array $source): array
    {
        $list = $source['documentStatusList'] ?? [];
        if ($list === [] || $list === ['']) {
            return [];
        }
        if (! is_array($list) || ! array_is_list($list) || count($list) !== 1) {
            throw new DomainException;
        }
        $entry = is_string($list[0]) ? ['documentStatus' => $list[0]] : $list[0];
        if (! is_array($entry) || (! isset($entry['documentStatus']) && ! isset($entry['validationStatus']))
            || isset($entry['document']) || isset($entry['documents']) || isset($entry['documentInfo'])) {
            throw new DomainException;
        }

        return [$this->status($entry)];
    }
}
