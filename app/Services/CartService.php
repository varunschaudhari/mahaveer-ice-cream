<?php

declare(strict_types=1);

namespace App\Services;

use App\Db;
use App\ValidationException;
use PDO;

/**
 * Checks cart lines sent by a browser against the database and prices them from the database.
 * Prices sent by the browser are never used. Counter carts (M2) and online carts (M3) share it.
 */
final class CartService
{
    public const MAX_QTY = 50;
    public const MAX_LINES = 50;

    private readonly PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Db::pdo();
    }

    /** Bulk orders: quantities in hundredths (kg, packs), 0.01 … 999.99 (ARCHITECTURE §11). */
    public const MAX_BULK_QTY_HUNDREDTHS = 99999;

    /** Kinds of add-on a line can carry (migration 004, SPEC §5). */
    public const ADDON_FLAVOUR = 'flavour'; // second flavour's Half in the same plate as an ice cream Half
    public const ADDON_SCOOP = 'scoop';     // a scoop (that flavour's Half price) on a lassi / shake

    /**
     * @param array $lines list of ['variant_id' => int, 'qty' => int|string, 'addon' => ['kind' => 'flavour'|'scoop',
     *        'variant_id' => int] (optional)]; repeated lines (same variant and same add-on) are merged
     * @param string $channel 'counter', 'online' (also needs items.online_enabled) or 'bulk'
     *        (online items, decimal quantities, sold-out ignored: the event is days away; no add-ons)
     * @return list<array{variant_id: int, item_name: string, unit_paise: int, qty: string, addon: ?string, parent: ?int}>
     *         an add-on follows its line, with the same quantity; 'parent' is that line's index
     */
    public function validate(array $lines, string $channel = 'counter'): array
    {
        if ($lines === []) {
            throw ValidationException::one('_', 'cart.error.empty');
        }
        if (count($lines) > self::MAX_LINES) {
            throw ValidationException::one('_', 'cart.error.too_many');
        }

        $isBulk = $channel === 'bulk';
        $max = $isBulk ? self::MAX_BULK_QTY_HUNDREDTHS : self::MAX_QTY * 100;
        $qtyError = $isBulk ? 'cart.error.bulk_qty' : ['cart.error.qty', ['max' => self::MAX_QTY]];

        // Quantities are counted in hundredths so 2.5 kg and 3 packs use the same code.
        $wanted = []; // "variant|kind|addon variant" => [variant, kind, addon variant, hundredths]
        foreach ($lines as $line) {
            $variantId = is_array($line) ? self::positiveInt($line['variant_id'] ?? null) : null;
            $hundredths = is_array($line) ? self::parseQty($line['qty'] ?? null, $isBulk) : null;
            if ($variantId === null || $hundredths === null || $hundredths < 1) {
                throw ValidationException::one('_', $qtyError);
            }
            [$kind, $addonId] = self::addonOf($line);
            if ($kind !== null && $isBulk) {
                throw ValidationException::one('_', 'cart.error.addon');
            }
            $key = $variantId . '|' . $kind . '|' . $addonId;
            $wanted[$key] ??= [$variantId, $kind, $addonId, 0];
            $wanted[$key][3] += $hundredths;
            if ($wanted[$key][3] > $max) {
                throw ValidationException::one('_', $qtyError);
            }
        }

        $ids = [];
        foreach ($wanted as [$variantId, , $addonId]) {
            $ids[$variantId] = true;
            if ($addonId !== null) {
                $ids[$addonId] = true;
            }
        }
        $rows = $this->variantRows(array_keys($ids));

        $priced = [];
        foreach ($wanted as [$variantId, $kind, $addonId, $hundredths]) {
            $row = $this->sellableRow($rows, $variantId, $channel);
            $qty = $hundredths % 100 === 0 ? (string) intdiv($hundredths, 100) : hundredths_to_decimal($hundredths);
            $priced[] = [
                'variant_id' => $variantId,
                'item_name' => self::snapshotName($row),
                'unit_paise' => paise_from_decimal((string) $row['price']),
                'qty' => $qty,
                'addon' => null,
                'parent' => null,
            ];
            if ($kind === null) {
                continue;
            }
            $addon = $this->sellableRow($rows, $addonId, $channel);
            if (!self::addonAllowed($kind, $row, $addon)) {
                throw ValidationException::one('_', 'cart.error.addon');
            }
            $priced[] = [
                'variant_id' => $addonId,
                // A scoop is named by its flavour only ("वॅनिला / Vanilla"); a second flavour keeps its size.
                'item_name' => $kind === self::ADDON_SCOOP
                    ? mb_substr("{$addon['name_mr']} / {$addon['name_en']}", 0, 150)
                    : self::snapshotName($addon),
                'unit_paise' => paise_from_decimal((string) $addon['price']),
                'qty' => $qty,
                'addon' => $kind,
                'parent' => count($priced) - 1,
            ];
        }
        return $priced;
    }

    /**
     * Mixed plate: an ice cream Half + another flavour's Half. Scoop: any size of a drink + a
     * flavour's Half. "Half" = the item's first sellable size (sort order), as on the menu.
     */
    private static function addonAllowed(string $kind, array $line, array $addon): bool
    {
        if ($addon['addon_role'] !== 'flavour' || !$addon['is_first']) {
            return false;
        }
        return $kind === self::ADDON_FLAVOUR
            ? $line['addon_role'] === 'flavour' && $line['is_first'] && (int) $line['item_id'] !== (int) $addon['item_id']
            : $line['addon_role'] === 'drink';
    }

    /** @return array{0: ?string, 1: ?int} add-on kind and variant id, both null for a plain line */
    private static function addonOf(array $line): array
    {
        $addon = $line['addon'] ?? null;
        if ($addon === null || $addon === [] || $addon === '') {
            return [null, null];
        }
        $kind = is_array($addon) ? ($addon['kind'] ?? null) : null;
        $variantId = is_array($addon) ? self::positiveInt($addon['variant_id'] ?? null) : null;
        if (!in_array($kind, [self::ADDON_FLAVOUR, self::ADDON_SCOOP], true) || $variantId === null) {
            throw ValidationException::one('_', 'cart.error.addon');
        }
        return [$kind, $variantId];
    }

    private static function positiveInt(mixed $value): ?int
    {
        $int = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $int === false ? null : $int;
    }

    /** @return array<int, array> variant id → row with item, category and add-on details */
    private function variantRows(array $ids): array
    {
        $stmt = $this->db->prepare(
            'SELECT v.id, v.item_id, v.label_mr, v.label_en, v.price, v.is_active AS variant_active,
                    i.name_mr, i.name_en, i.is_active AS item_active, i.is_available, i.online_enabled,
                    c.is_active AS category_active, c.addon_role,
                    v.id = (SELECT v2.id FROM item_variants v2
                            WHERE v2.item_id = v.item_id AND v2.is_active = 1 AND v2.price > 0
                            ORDER BY v2.sort_order, v2.id LIMIT 1) AS is_first
             FROM item_variants v
             JOIN items i ON i.id = v.item_id
             JOIN categories c ON c.id = i.category_id
             WHERE v.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'
        );
        $stmt->execute($ids);
        $rows = [];
        foreach ($stmt->fetchAll() as $row) {
            $rows[(int) $row['id']] = $row;
        }
        return $rows;
    }

    /** The variant's row, or why it cannot be sold now. */
    private function sellableRow(array $rows, int $variantId, string $channel): array
    {
        $row = $rows[$variantId] ?? null;
        if ($row === null) {
            throw ValidationException::one('_', 'cart.error.unknown');
        }
        $price = paise_from_decimal((string) $row['price']);
        $sellable = $row['variant_active'] && $row['item_active'] && $row['category_active'] && $price > 0
            && ($channel === 'counter' || $row['online_enabled']);
        if (!$sellable) {
            throw ValidationException::one('_', ['cart.error.unavailable', ['item' => $row['name_mr']]]);
        }
        if ($channel !== 'bulk' && !$row['is_available']) {
            throw ValidationException::one('_', ['cart.error.sold_out', ['item' => $row['name_mr']]]);
        }
        return $row;
    }

    /**
     * Quantity → hundredths, or null. Normal orders: whole numbers only. Bulk: up to 2 decimals
     * ('2.5' kg → 250). Accepts ints and numeric strings from JSON / forms.
     */
    public static function parseQty(mixed $qty, bool $allowDecimals): ?int
    {
        if (is_int($qty)) {
            return $qty * 100;
        }
        if (is_float($qty) && $allowDecimals) {
            $qty = (string) round($qty, 2);
        }
        if (!is_string($qty)) {
            return null;
        }
        $qty = trim($qty);
        if (!preg_match($allowDecimals ? '/^\d{1,3}(\.\d{1,2})?$/' : '/^\d{1,3}$/', $qty)) {
            return null;
        }
        return decimal_to_hundredths($qty);
    }

    /**
     * Name saved on the order line, both languages: "बदाम शेक (फुल) / Badam Shake (Full)".
     * Bills print the Marathi part (see marathi_name()); price changes never alter it.
     */
    public static function snapshotName(array $row): string
    {
        $name = "{$row['name_mr']} ({$row['label_mr']}) / {$row['name_en']} ({$row['label_en']})";
        return mb_substr($name, 0, 150);
    }
}
