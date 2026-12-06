import {
    ProductFormField,
    productInputClass,
} from '@/components/admin/product-form-field';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';

/** DISC-167: matches ProductRequest::MAX_SOLD_COUNT. */
export const MAX_SOLD_COUNT = 10_000_000;

/**
 * Digits only, so a minus sign, decimal point, letter or "e" can't be typed;
 * never above MAX_SOLD_COUNT. Empty stays empty (saved as 0).
 */
export function cleanSoldCount(value: string): string {
    const digits = value.replace(/\D/g, '').replace(/^0+(?=\d)/, '');

    if (digits === '') {
        return '';
    }

    return Number(digits) > MAX_SOLD_COUNT ? String(MAX_SOLD_COUNT) : digits;
}

/**
 * DISC-167: the product's "N sold" number, shown on the product page when it
 * is above 0. Every order adds its quantity automatically.
 */
export function ProductSoldCountCard({
    value,
    error,
    onChange,
}: {
    value: string;
    error?: string;
    onChange: (value: string) => void;
}): React.JSX.Element {
    return (
        <Card className="shadow-sm">
            <CardHeader className="border-b border-slate-100">
                <CardTitle className="text-sm font-semibold text-slate-700">
                    Sold Count
                </CardTitle>
            </CardHeader>
            <CardContent className="pt-3">
                <ProductFormField label="Sold count" error={error}>
                    <input
                        type="text"
                        inputMode="numeric"
                        autoComplete="off"
                        maxLength={8}
                        className={productInputClass(error)}
                        value={value}
                        onChange={(event) =>
                            onChange(cleanSoldCount(event.target.value))
                        }
                        placeholder="0"
                    />
                    <p className="mt-1 text-xs text-slate-600">
                        Shown on the product page as &ldquo;N sold&rdquo; when
                        above 0. Every order adds its quantity automatically.
                        Whole numbers up to{' '}
                        {MAX_SOLD_COUNT.toLocaleString('en-US')}; leave blank
                        for 0.
                    </p>
                </ProductFormField>
            </CardContent>
        </Card>
    );
}
