/**
 * Screens that take the whole phone: the till, and a document being made. The
 * tab bar steps aside so their own total and action stay under the thumb.
 */
const FOCUSED_SCREENS = new Set([
    '/ponto-de-venda',
    '/documents/invoices/create',
    '/orcamentos/novo',
    '/guias/nova',
]);

export function isFocusedPath(path: string): boolean {
    const location = path.replace(/\/$/, '');

    return (
        FOCUSED_SCREENS.has(location) ||
        /^\/documents\/invoices\/[^/]+\/edit$/.test(location) ||
        /^\/guias\/[^/]+\/editar$/.test(location) ||
        /^\/orcamentos\/[^/]+$/.test(location)
    );
}
