export interface VatTreatment {
    value: string;
    label: string;
    type: string;
    code: string | null;
    percentage: string;
    exemption_code: string | null;
    operation: string | null;
    operations: string[];
}

interface VatFields {
    tax_type: string;
    tax_code: string | null;
    tax_percentage: string;
    tax_exemption_code: string | null;
}

export function vatFields(tax: VatTreatment): VatFields {
    return {
        tax_type: tax.type,
        tax_code: tax.code,
        tax_percentage: tax.percentage,
        tax_exemption_code: tax.exemption_code,
    };
}

export function selectedVat(taxes: VatTreatment[], line: VatFields) {
    return taxes.find(
        (tax) =>
            tax.type === line.tax_type &&
            tax.code === (line.tax_code || null) &&
            tax.exemption_code === (line.tax_exemption_code || null) &&
            line.tax_percentage !== '' &&
            Number(tax.percentage) === Number(line.tax_percentage),
    );
}

export function vatForKind(taxes: VatTreatment[], kind: string) {
    return taxes.filter(
        (tax) =>
            !tax.operation || (tax.operation === 'TB') === (kind === 'product'),
    );
}
