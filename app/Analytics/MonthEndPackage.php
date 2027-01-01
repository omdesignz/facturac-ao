<?php

namespace App\Analytics;

use App\AgtEnvironment;
use App\Fiscal\Saft\SaftExporter;
use App\Fiscal\Saft\SaftValidator;
use App\Models\ExpenseAttachment;
use App\Models\FiscalDocument;
use App\Models\LegalEntity;
use App\Support\PrivateEvidence;
use Carbon\CarbonImmutable;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use ZipArchive;

/** @phpstan-import-type Sheet from FinanceWorkbook */
final readonly class MonthEndPackage
{
    public function __construct(
        private FinanceWorkbook $workbook,
        private PrivateEvidence $files,
        private SaftExporter $saft,
        private SaftValidator $validator,
    ) {}

    /** @param array<string,mixed> $data */
    public function excel(LegalEntity $company, array $data): Response
    {
        $month = $data['summary']['month'];

        return $this->workbook->download($company, 'Fecho mensal · '.$month, 'fecho-'.$month, $this->sheets($data));
    }

    /** @param array<string,mixed> $data
     * @return array<string,Sheet>
     */
    private function sheets(array $data): array
    {
        $s = $data['summary'];
        $d = $data['details'];
        $dates = $s['from'].' a '.$s['to'];
        $documents = ['Emissão' => 'date', 'Documento' => 'text', 'Cliente' => 'wide', 'NIF' => 'text', 'Moeda' => 'code'];
        $purchases = ['Compra' => 'date', 'Documento' => 'text', 'Fornecedor' => 'wide', 'NIF' => 'text', 'Moeda' => 'code'];
        $balances = ['Vencimento' => 'date', 'Saldo' => 'money'];
        $overall = $tax = [];
        foreach ($s['totals'] as $row) {
            $overall[] = [$row['currency'], $row['sales'], $row['expenses'], $row['receipts'], $row['paid'], $row['receivable'], $row['payable']];
            $tax[] = [$row['currency'], $row['vat'], $row['purchaseTax'], $row['currency'] === 'AOA' ? ($s['simplified']['estimate'] ?? null) : null,
                $row['currency'] === 'AOA' ? ($s['simplified']['review'] ?? null) : null];
        }
        $steps = array_map(fn (array $step): array => [$step['title'], $step['manual'] ? 'Equipa' : 'Facturac', $step['done'] ? 'Concluído' : 'Por rever', $step['detail']], $s['checks']);
        $warning = $s['counts']['taxIncomplete'] ? ' Existem documentos sem discriminação do IVA.' : '';

        return [
            'Resumo' => ['note' => $dates.' · Produção. Vendas após notas de crédito. Recebimentos pela data do documento. Saldos à data de corte. Compras por conferir fora do saldo.',
                'columns' => ['Moeda' => 'code', 'Vendas' => 'money', 'Compras' => 'money', 'Recebimentos' => 'money', 'Pagamentos' => 'money', 'A receber' => 'money', 'A pagar' => 'money'], 'rows' => $overall],
            'Revisão' => ['note' => $dates.' · '.($s['completed'] ? 'Revisão concluída em '.$s['completed'] : 'Revisão em curso').'. Nenhuma comunicação fiscal.',
                'columns' => ['Verificação' => 'wide', 'Responsável' => 'text', 'Estado' => 'text', 'Observação' => 'wide'], 'rows' => $steps],
            'Impostos' => ['note' => ($s['regime'] ?? 'Regime por confirmar').' · Apenas linhas de IVA identificadas. Os impostos das compras não representam IVA dedutível. Confirme com o contabilista.'.$warning,
                'columns' => ['Moeda' => 'code', 'IVA nas vendas' => 'money', 'Impostos nas compras' => 'money', 'Estimativa simplificada' => 'money', 'Base a rever' => 'money'], 'rows' => $tax],
            'Vendas' => ['note' => $dates.' · Valores originais. A coluna Facturação desconta NC e exclui documentos inválidos, anulados e recibos separados.',
                'columns' => [...$documents, 'Líquido' => 'money', 'Impostos' => 'money', 'Total' => 'money', 'Facturação' => 'money', 'IVA nas vendas' => 'money', 'Estado AGT' => 'text'], 'rows' => $d['sales']],
            'Compras' => ['note' => $dates.' · Despesas importadas e confirmadas na empresa.',
                'columns' => [...$purchases, 'Líquido' => 'money', 'Impostos' => 'money', 'Total' => 'money', 'Categoria' => 'text', 'Vencimento' => 'date'], 'rows' => $d['expenses']],
            'Recebimentos' => ['note' => $dates.' · Documentos com pagamento próprio e recibos. Não voltar a somar às vendas.',
                'columns' => [...$documents, 'Pagamento' => 'date', 'Recebido' => 'money', 'Estado AGT' => 'text'], 'rows' => $d['receipts']],
            'Pagamentos' => ['note' => $dates.' · Registos internos por data de pagamento. Os estornos ficam de fora.',
                'columns' => ['Pagamento' => 'date', 'Documento' => 'text', 'Fornecedor' => 'wide', 'NIF' => 'text', 'Moeda' => 'code', 'Valor' => 'money', 'Referência' => 'wide'], 'rows' => $d['payments']],
            'A receber' => ['note' => 'Saldo por documento até '.$s['to'].'. Inclui saldos de meses anteriores.', 'columns' => [...$documents, ...$balances], 'rows' => $d['receivables']],
            'A pagar' => ['note' => 'Saldo por compra acompanhada até '.$s['to'].'. Sem estimativas para compras por conferir.', 'columns' => [...$purchases, ...$balances], 'rows' => $d['payables']],
            ...($d['bank'] ? ['Banco' => ['note' => $dates.' · Conferência interna dos movimentos importados. A correspondência não altera os saldos.',
                'columns' => ['Movimento' => 'date', 'Conta' => 'text', 'Moeda' => 'code', 'Entrada ou saída' => 'money', 'Conferência' => 'wide', 'Identificador' => 'wide', 'Revisão' => 'number'], 'rows' => $d['bank']]] : []),
            'Comprovativos' => ['note' => 'Índice dos anexos privados. Seleccione a opção de incluir os comprovativos ao preparar o ZIP.',
                'columns' => ['Identificador' => 'wide', 'Documento' => 'text', 'NIF' => 'text', 'Origem' => 'text', 'Tipo' => 'code', 'Bytes' => 'number'], 'rows' => $d['proofs']],
        ];
    }

    /** @param array<string,mixed> $data */
    public function archive(LegalEntity $company, array $data, bool $proofs, bool $saft): BinaryFileResponse
    {
        $summary = $data['summary'];
        $month = $summary['month'];
        $files = $proofs ? $data['details']['proofs'] : [];
        if (array_sum(array_column($files, 5)) > 256 * 1024 * 1024 || count($files) > 500) {
            throw ValidationException::withMessages(['proofs' => 'Os anexos excedem 500 ficheiros ou 256 MB. Exporte sem comprovativos e descarregue-os nas despesas.']);
        }
        $xml = null;
        if ($saft) {
            Gate::authorize('viewAny', FiscalDocument::class);
            try {
                $xml = $this->saft->export($company, CarbonImmutable::parse($summary['from'])->startOfDay(), CarbonImmutable::parse($summary['to'])->endOfDay(), environment: AgtEnvironment::Production);
                $this->validator->assertValid($xml);
            } catch (RuntimeException) {
                throw ValidationException::withMessages(['saft' => 'O SAF-T não passou a validação. Reveja o período em SAF-T ou prepare o ZIP sem XML.']);
            }
        }
        $xlsx = $this->workbook->bytes($company, 'Fecho mensal · '.$month, $this->sheets($data));
        $path = tempnam(sys_get_temp_dir(), 'fecho-');
        if ($path === false) {
            throw new RuntimeException('Ficheiro temporário indisponível.');
        }
        $success = false;
        $temps = [];
        $zip = new ZipArchive;
        try {
            if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Não foi possível iniciar o arquivo.');
            }
            $added = $zip->addFromString("Fecho-{$month}.xlsx", $xlsx);
            if ($xml !== null) {
                $added = $added && $zip->addFromString("SAF-T-{$month}.xml", $xml);
            }
            foreach (array_chunk($files, 50) as $batch) {
                $attachments = ExpenseAttachment::query()->whereIn('expense_id', $company->expenses()->select('id')->where('workspace_id', $company->workspace_id))
                    ->whereIn('public_id', array_column($batch, 0))->get()->keyBy('public_id');
                foreach ($batch as $row) {
                    $file = $attachments->get($row[0]);
                    if (! $file || ! in_array($file->extension, ['pdf', 'jpg', 'png'], true)) {
                        throw ValidationException::withMessages(['proofs' => 'Um anexo mudou. Actualize o relatório.']);
                    }
                    $bytes = $this->files->read($company->workspace_id, $company->id, $file->path);
                    $tmp = tempnam(sys_get_temp_dir(), 'prova-');
                    if ($tmp === false) {
                        throw new RuntimeException('Ficheiro temporário indisponível.');
                    }
                    $temps[] = $tmp;
                    if (! hash_equals($file->digest, hash('sha256', $bytes)) || file_put_contents($tmp, $bytes) !== $file->bytes) {
                        throw ValidationException::withMessages(['proofs' => 'Não foi possível verificar um comprovativo.']);
                    }
                    unset($bytes);
                    $added = $added && $zip->addFile($tmp, 'Comprovativos/'.$file->public_id.'.'.$file->extension);
                }
            }
            $index = implode("\r\n", [
                'Fecho mensal de '.$company->legal_name, 'De '.$summary['from'].' a '.$summary['to'].' (Luanda)',
                'Abra o ficheiro Excel para consultar os valores e o estado da revisão.',
                'Comprovativos incluídos · '.count($files).' de '.$summary['counts']['proofs'],
                $xml === null ? 'SAF-T não incluído.' : 'SAF-T de facturação para arquivo e revisão.',
                'Conteúdo privado. Partilhe apenas com o contabilista autorizado.',
            ]);
            $added = $added && $zip->addFromString('Conteudo.txt', $index);
            if (! $zip->close() || ! $added) {
                throw new RuntimeException('Não foi possível concluir o arquivo.');
            }
            $response = response()->download($path, "fecho-{$month}.zip", ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'])->deleteFileAfterSend(true);
            $success = true;

            return $response;
        } finally {
            unset($zip);
            foreach ($temps as $tmp) {
                if (is_file($tmp)) {
                    unlink($tmp);
                }
            }
            if (! $success && is_file($path)) {
                unlink($path);
            }
        }
    }
}
