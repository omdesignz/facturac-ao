/** Keep provider details out of the form and give the reader a useful next step. */
export function passkeyMessage(
    error: Pick<Error, 'name'>,
    action: 'login' | 'register',
): string {
    switch (error.name) {
        case 'UserCancelledError':
            return action === 'login'
                ? 'Confirmação cancelada. Tente de novo ou entre com a palavra-passe.'
                : 'Criação cancelada. Pode voltar a adicionar a chave quando quiser.';
        case 'PasskeyExistsError':
            return 'Já existe uma chave de acesso para esta conta neste dispositivo.';
        case 'NotSupportedError':
            return action === 'login'
                ? 'Este navegador não suporta chaves de acesso. Entre com a palavra-passe.'
                : 'Para criar uma chave de acesso, use um navegador compatível.';
        case 'InvalidDomainError':
            return 'Não pode usar chaves de acesso neste endereço. Confirme o endereço do site.';
        default:
            return action === 'login'
                ? 'Não foi possível confirmar a chave. Tente de novo ou entre com a palavra-passe.'
                : 'Não foi possível guardar a chave. Confirme a sua sessão e tente de novo.';
    }
}
