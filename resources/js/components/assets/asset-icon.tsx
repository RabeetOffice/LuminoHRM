import { assetIcon, assetTone } from '@/lib/asset-icons';
import { cn } from '@/lib/utils';

const SIZES = {
    sm: ['size-7 rounded-md', 'size-3.5'],
    md: ['size-9 rounded-lg', 'size-4.5'],
    lg: ['size-14 rounded-xl', 'size-7'],
} as const;

/**
 * A tinted tile with the icon for what an asset is (a laptop, a mouse, a chair ...), read from its category and, when
 * the category is generic, from its name (resources/js/lib/asset-icons.ts). Decoration only: the text beside it says
 * the same thing.
 */
export function AssetIcon({
    category,
    name,
    size = 'md',
    className,
}: {
    category: string | null | undefined;
    name?: string | null;
    size?: keyof typeof SIZES;
    className?: string;
}) {
    const Icon = assetIcon(category, name);
    const [box, glyph] = SIZES[size];

    return (
        <span
            aria-hidden="true"
            className={cn(
                'inline-flex shrink-0 items-center justify-center',
                box,
                assetTone(category, name),
                className,
            )}
        >
            <Icon className={glyph} />
        </span>
    );
}
