export function connectionRecovery(
    check:
        | { status: string; http_status: number | null; error_codes: string[] }
        | undefined,
): string {
    if (!check || check.status === 'passed') {
        return 'A verificação consulta as séries e não emite facturas. Depois importe as séries autorizadas.';
    }

    if (check.status === 'running') {
        return 'A verificação está em curso. Aguarde e actualize a página antes de tentar novamente.';
    }

    if (check.error_codes.some((code) => code.startsWith('LOCAL_'))) {
        return 'Conclua os requisitos assinalados. Confira as referências das chaves e os dados do produtor em Acesso.';
    }

    if (check.http_status === 401 || check.http_status === 403) {
        return 'O acesso foi recusado. Reveja as credenciais da API e a associação ao NIF. Não altere a palavra-passe do Portal do Contribuinte.';
    }

    if (
        check.http_status === null ||
        check.http_status === 429 ||
        check.http_status >= 500
    ) {
        return 'A AGT não confirmou a consulta. Aguarde um minuto e use Verificar ligação AGT novamente. Se o erro persistir, consulte a hora e o código da última tentativa no Histórico.';
    }

    return 'A AGT não aceitou a verificação. Confira o NIF e a associação ao ambiente de testes antes de alterar as credenciais.';
}
