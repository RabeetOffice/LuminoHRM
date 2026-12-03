import {
    Armchair,
    Backpack,
    BatteryCharging,
    Cable,
    HardDrive,
    Headphones,
    KeyRound,
    LampDesk,
    Laptop,
    Monitor,
    Mouse,
    Package,
    PcCase,
    Printer,
    Projector,
    Router,
    Signal,
    Smartphone,
    Speaker,
    Tablet,
    Usb,
    Webcam,
    Keyboard,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';

/** What an asset is, as far as its icon goes. */
export type AssetKind =
    | 'webcam'
    | 'headset'
    | 'keyboard'
    | 'mouse'
    | 'monitor'
    | 'laptop'
    | 'desktop'
    | 'tablet'
    | 'sim'
    | 'phone'
    | 'charger'
    | 'usb'
    | 'storage'
    | 'printer'
    | 'network'
    | 'chair'
    | 'desk'
    | 'bag'
    | 'licence'
    | 'projector'
    | 'speaker'
    | 'power'
    | 'other';

/**
 * Keywords per kind, tried in this order (the more specific first: "laptop bag" is a bag, "laptop charger" a charger,
 * "USB cable" a cable, "desktop" a computer and not a desk). Matched case-insensitively as whole words; a trailing "s" is allowed.
 */
const RULES: ReadonlyArray<[AssetKind, RegExp]> = [
    ['webcam', /\b(web ?cams?|cameras?)\b/],
    [
        'headset',
        /\b(head ?sets?|head ?phones?|ear ?phones?|ear ?buds?|airpods|handsfree|hands-free)\b/,
    ],
    ['bag', /\b(bags?|back ?packs?|sleeves?|cases?)\b/],
    ['keyboard', /\bkey ?boards?\b/],
    [
        'charger',
        /\b(chargers?|cables?|adapters?|adaptors?|power ?bricks?|hdmi|dongles?|docks?|docking)\b/,
    ],
    ['mouse', /\b(mouse|mice|track ?pads?|track ?balls?)\b/],
    ['monitor', /\b(monitors?|displays?|screens?|lcds?|leds?)\b/],
    [
        'laptop',
        /\b(laptops?|note ?books?|mac ?books?|think ?pads?|chrome ?books?|ultrabooks?|elitebooks?)\b/,
    ],
    [
        'desktop',
        /\b(desktops?|pcs?|computers?|cpus?|workstations?|imacs?|towers?|mac ?minis?|all[- ]in[- ]ones?)\b/,
    ],
    ['tablet', /\b(tablets?|ipads?|tabs?)\b/],
    ['sim', /\b(sims?|sim ?cards?|e-?sims?|data ?cards?)\b/],
    [
        'phone',
        /\b(phones?|mobiles?|iphones?|smart ?phones?|cell ?phones?|android|handsets?)\b/,
    ],
    ['usb', /\b(usbs?|flash ?drives?|pen ?drives?|thumb ?drives?)\b/],
    ['storage', /\b(hard ?drives?|hdds?|ssds?|storage|disks?|drives?|nas)\b/],
    ['printer', /\b(printers?|scanners?|copiers?|photocopiers?)\b/],
    [
        'network',
        /\b(routers?|network(ing)?|switch(es)?|wi-?fi|modems?|access ?points?|firewalls?)\b/,
    ],
    ['chair', /\b(chairs?|seats?|stools?)\b/],
    ['desk', /\b(desks?|tables?|furniture)\b/],
    ['licence', /\b(licen[cs]es?|software|subscriptions?|keys?)\b/],
    ['projector', /\bprojectors?\b/],
    ['speaker', /\b(speakers?|soundbars?)\b/],
    ['power', /\b(ups|batter(y|ies)|power ?banks?|inverters?)\b/],
];

const ICONS: Record<AssetKind, LucideIcon> = {
    webcam: Webcam,
    headset: Headphones,
    keyboard: Keyboard,
    mouse: Mouse,
    monitor: Monitor,
    laptop: Laptop,
    desktop: PcCase,
    tablet: Tablet,
    sim: Signal,
    phone: Smartphone,
    charger: Cable,
    usb: Usb,
    storage: HardDrive,
    printer: Printer,
    network: Router,
    chair: Armchair,
    desk: LampDesk,
    bag: Backpack,
    licence: KeyRound,
    projector: Projector,
    speaker: Speaker,
    power: BatteryCharging,
    other: Package,
};

/** A soft tint per kind, so a list of assets reads at a glance (light and dark). */
const TONES: Record<AssetKind, string> = {
    webcam: 'bg-rose-50 text-rose-600 dark:bg-rose-500/15 dark:text-rose-300',
    headset:
        'bg-fuchsia-50 text-fuchsia-600 dark:bg-fuchsia-500/15 dark:text-fuchsia-300',
    keyboard:
        'bg-violet-50 text-violet-600 dark:bg-violet-500/15 dark:text-violet-300',
    mouse: 'bg-violet-50 text-violet-600 dark:bg-violet-500/15 dark:text-violet-300',
    monitor: 'bg-sky-50 text-sky-600 dark:bg-sky-500/15 dark:text-sky-300',
    laptop: 'bg-indigo-50 text-indigo-600 dark:bg-indigo-500/15 dark:text-indigo-300',
    desktop:
        'bg-indigo-50 text-indigo-600 dark:bg-indigo-500/15 dark:text-indigo-300',
    tablet: 'bg-cyan-50 text-cyan-600 dark:bg-cyan-500/15 dark:text-cyan-300',
    sim: 'bg-teal-50 text-teal-600 dark:bg-teal-500/15 dark:text-teal-300',
    phone: 'bg-teal-50 text-teal-600 dark:bg-teal-500/15 dark:text-teal-300',
    charger:
        'bg-amber-50 text-amber-600 dark:bg-amber-500/15 dark:text-amber-300',
    usb: 'bg-orange-50 text-orange-600 dark:bg-orange-500/15 dark:text-orange-300',
    storage:
        'bg-orange-50 text-orange-600 dark:bg-orange-500/15 dark:text-orange-300',
    printer:
        'bg-slate-100 text-slate-600 dark:bg-slate-500/20 dark:text-slate-300',
    network:
        'bg-emerald-50 text-emerald-600 dark:bg-emerald-500/15 dark:text-emerald-300',
    chair: 'bg-lime-50 text-lime-700 dark:bg-lime-500/15 dark:text-lime-300',
    desk: 'bg-lime-50 text-lime-700 dark:bg-lime-500/15 dark:text-lime-300',
    bag: 'bg-yellow-50 text-yellow-700 dark:bg-yellow-500/15 dark:text-yellow-300',
    licence: 'bg-blue-50 text-blue-600 dark:bg-blue-500/15 dark:text-blue-300',
    projector:
        'bg-pink-50 text-pink-600 dark:bg-pink-500/15 dark:text-pink-300',
    speaker: 'bg-pink-50 text-pink-600 dark:bg-pink-500/15 dark:text-pink-300',
    power: 'bg-amber-50 text-amber-600 dark:bg-amber-500/15 dark:text-amber-300',
    other: 'bg-muted text-muted-foreground',
};

/** The kind a piece of text names, or null when it names none of them. */
export function kindOf(text: string | null | undefined): AssetKind | null {
    const value = (text ?? '').toLocaleLowerCase().trim();

    if (value === '') {
        return null;
    }

    for (const [kind, pattern] of RULES) {
        if (pattern.test(value)) {
            return kind;
        }
    }

    return null;
}

/**
 * What an asset is: its category decides (HR chose it), and the asset's own name is the fallback when the category is
 * generic ("Other", "Accessories" ...). "other" when neither says.
 */
export function assetKind(
    category: string | null | undefined,
    name?: string | null,
): AssetKind {
    return kindOf(category) ?? kindOf(name) ?? 'other';
}

export function assetIcon(
    category: string | null | undefined,
    name?: string | null,
): LucideIcon {
    return ICONS[assetKind(category, name)];
}

export function assetTone(
    category: string | null | undefined,
    name?: string | null,
): string {
    return TONES[assetKind(category, name)];
}
