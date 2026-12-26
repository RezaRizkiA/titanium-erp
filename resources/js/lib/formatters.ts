export function formatCurrency(value: number | string, currencyCode = 'IDR'): string {
    const numeric = typeof value === 'string' ? Number(value) : value;
    const safeValue = Number.isFinite(numeric) ? numeric : 0;

    return new Intl.NumberFormat('id-ID', {
        style: 'currency',
        currency: currencyCode,
        minimumFractionDigits: 0,
        maximumFractionDigits: 2,
    }).format(safeValue);
}

export function formatPaymentTerms(days: number): string {
    return days <= 0 ? 'COD' : `NET ${days} Days`;
}
