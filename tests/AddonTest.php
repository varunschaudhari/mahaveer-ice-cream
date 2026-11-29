<?php

declare(strict_types=1);

namespace Tests;

use App\Lang;
use App\Services\BillFormatter;
use App\Services\CartService;
use App\Services\MenuService;
use App\Services\OrderService;
use App\Services\ReportService;
use App\Services\TableService;
use App\ValidationException;
use DateTimeImmutable;

/** Add-ons on a bill line: mixed plate and a scoop on a drink (migration 004, SPEC §5). */
final class AddonTest extends DatabaseTestCase
{
    private CartService $cart;
    private OrderService $orders;
    private DateTimeImmutable $now;
    private int $staffId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cart = new CartService($this->db());
        $this->orders = new OrderService($this->db());
        $this->now = new DateTimeImmutable('2026-11-29 18:00');
        $this->db()->exec("INSERT INTO staff (name, role) VALUES ('Ramesh', 'staff')");
        $this->staffId = (int) $this->db()->lastInsertId();
        $this->db()->exec("DELETE FROM settings WHERE setting_key = 'upi_id'"); // takeaway: pay at the counter
    }

    private function variant(string $itemEn, string $labelEn): int
    {
        $stmt = $this->db()->prepare(
            'SELECT v.id FROM item_variants v JOIN items i ON i.id = v.item_id WHERE i.name_en = ? AND v.label_en = ?'
        );
        $stmt->execute([$itemEn, $labelEn]);
        return (int) $stmt->fetchColumn();
    }

    private function plate(int $qty = 1): array
    {
        return ['variant_id' => $this->variant('Vanilla', 'Half'), 'qty' => $qty,
            'addon' => ['kind' => 'flavour', 'variant_id' => $this->variant('Gulkand', 'Half')]];
    }

    private function shakeWithScoop(int $qty = 1): array
    {
        return ['variant_id' => $this->variant('Badam Shake', 'Full'), 'qty' => $qty,
            'addon' => ['kind' => 'scoop', 'variant_id' => $this->variant('Vanilla', 'Half')]];
    }

    private function errorOf(callable $fn): string|array
    {
        try {
            $fn();
        } catch (ValidationException $e) {
            return $e->first();
        }
        self::fail('Expected a ValidationException');
    }

    private function counterBill(array $lines, string $service = 'dine_in'): array
    {
        return $this->orders->createCounterOrder([
            'order_key' => bin2hex(random_bytes(16)),
            'lines' => $lines,
            'service_type' => $service,
            'payment_method' => 'cash',
        ], $this->staffId, $this->now);
    }

    // ---------- prices ----------

    public function testMixedPlateCostsBothHalves(): void
    {
        $order = $this->counterBill([$this->plate(2)]);

        self::assertSame('70.00', $order['total']); // 2 × (Vanilla ₹15 + Gulkand ₹20)
        [$vanilla, $gulkand] = $order['items'];
        self::assertNull($vanilla['parent_id']);
        self::assertSame(['flavour', (int) $vanilla['id'], '2.00', '20.00', '40.00'],
            [$gulkand['addon'], (int) $gulkand['parent_id'], $gulkand['qty'], $gulkand['unit_price'], $gulkand['line_total']]);
        self::assertSame('गुलकंद (हाफ) / Gulkand (Half)', $gulkand['item_name']);
    }

    public function testScoopOnAShakeCostsTheFlavoursHalf(): void
    {
        $order = $this->counterBill([$this->shakeWithScoop()]);

        self::assertSame('95.00', $order['total']); // Badam Shake Full ₹80 + Vanilla Half ₹15
        $scoop = $order['items'][1];
        self::assertSame(['scoop', 'वॅनिला / Vanilla', '15.00'], [$scoop['addon'], $scoop['item_name'], $scoop['unit_price']]);
    }

    public function testParcelAndOnlineOrdersWorkWithAddons(): void
    {
        self::assertSame('100.00', $this->counterBill([$this->shakeWithScoop()], 'parcel')['total']); // + ₹5 parcel

        $takeaway = $this->orders->placeTakeaway([
            'order_key' => bin2hex(random_bytes(16)), 'name' => 'Asha', 'mobile' => '9876543210', 'slot' => '19:30',
            'note' => '', 'lines' => [$this->plate()],
        ], $this->now);
        self::assertSame('40.00', $takeaway['total']); // ₹35 + ₹5 parcel
        self::assertSame('flavour', $takeaway['items'][1]['addon']);
    }

    // ---------- rules ----------

    public function testOnlyAllowedCombinationsPass(): void
    {
        $vanillaHalf = $this->variant('Vanilla', 'Half');
        $vanillaFull = $this->variant('Vanilla', 'Full');
        $gulkandHalf = $this->variant('Gulkand', 'Half');
        $gulkandFull = $this->variant('Gulkand', 'Full');
        $shake = $this->variant('Badam Shake', 'Full');
        $lassi = $this->variant('Plain Lassi', 'Half');
        $bad = [
            'flavour on a Full plate' => [$vanillaFull, 'flavour', $gulkandHalf],
            'the same flavour twice' => [$vanillaHalf, 'flavour', $vanillaHalf],
            'a Full as second flavour' => [$vanillaHalf, 'flavour', $gulkandFull],
            'scoop on an ice cream' => [$vanillaHalf, 'scoop', $gulkandHalf],
            'scoop of a Full' => [$shake, 'scoop', $vanillaFull],
            'a drink as the scoop' => [$shake, 'scoop', $lassi],
            'second flavour on a drink' => [$shake, 'flavour', $vanillaHalf],
        ];
        foreach ($bad as $case => [$line, $kind, $addon]) {
            self::assertSame('cart.error.addon', $this->errorOf(
                fn () => $this->cart->validate([['variant_id' => $line, 'qty' => 1, 'addon' => ['kind' => $kind, 'variant_id' => $addon]]])
            ), $case);
        }
        self::assertSame('cart.error.addon', $this->errorOf(
            fn () => $this->cart->validate([['variant_id' => $shake, 'qty' => 1, 'addon' => ['kind' => 'topping', 'variant_id' => $vanillaHalf]]])
        ));
        self::assertSame('cart.error.addon', $this->errorOf(fn () => $this->cart->validate([$this->shakeWithScoop()], 'bulk')));
        // A scoop on the "Lassi + Ice Cream" combo is fine too: it is a drink (decision: keep both).
        self::assertCount(2, $this->cart->validate([['variant_id' => $this->variant('Lassi + Ice Cream', 'Half'), 'qty' => 1,
            'addon' => ['kind' => 'scoop', 'variant_id' => $gulkandHalf]]]));
    }

    public function testASoldOutFlavourCannotBeChosen(): void
    {
        $this->db()->exec("UPDATE items SET is_available = 0 WHERE name_en = 'Gulkand'");
        $error = $this->errorOf(fn () => $this->cart->validate([$this->plate()]));
        self::assertSame(['cart.error.sold_out', ['item' => 'गुलकंद']], $error);
    }

    public function testOnlyTheSameCombinationIsMerged(): void
    {
        $plain = ['variant_id' => $this->variant('Vanilla', 'Half'), 'qty' => 1];
        $lines = $this->cart->validate([$plain, $this->plate(), $plain, $this->plate(2)]);

        self::assertSame(
            [['2', null, null], ['3', null, null], ['3', 'flavour', 1]], // 1 + 1 plain, 1 + 2 plates
            array_map(static fn (array $l): array => [$l['qty'], $l['addon'], $l['parent']], $lines)
        );
    }

    public function testTheMenuMarksWhatCanTakeAnAddon(): void
    {
        $menu = (new MenuService($this->db()))->counterMenu();
        $byName = [];
        $others = [];
        foreach ($menu as $category) {
            foreach ($category['items'] as $item) {
                $byName[$item['name_en']] = array_column($item['variants'], 'addon');
                if ($category['addon_role'] === 'none') {
                    $others = array_merge($others, array_column($item['variants'], 'addon'));
                }
            }
        }
        self::assertSame(['flavour', ''], $byName['Vanilla']);   // Half only
        self::assertSame(['drink', 'drink'], $byName['Badam Shake']);
        self::assertNotSame([], $others);
        self::assertSame([''], array_values(array_unique($others))); // Shrikhand etc.: no extras
    }

    public function testTheOwnerChoosesWhichCategoriesTakeExtras(): void
    {
        $menu = new MenuService($this->db());
        $ownerId = $this->makeOwner();
        $kulfi = (int) $this->db()->query("SELECT id FROM categories WHERE name_en = 'Kulfi'")->fetchColumn();
        $form = ['name_mr' => 'कुल्फी', 'name_en' => 'Kulfi', 'sort_order' => '4', 'is_active' => '1'];

        $menu->saveCategory($kulfi, $form + ['addon_role' => 'drink'], $ownerId);
        self::assertSame('drink', $menu->findCategory($kulfi)['addon_role']);
        $menu->saveCategory($kulfi, $form, $ownerId); // an older form without the field keeps it
        self::assertSame('drink', $menu->findCategory($kulfi)['addon_role']);
        self::assertSame('none', $menu->findCategory($menu->saveCategory(null, ['name_en' => 'Cones', 'name_mr' => 'कोन'] + $form, $ownerId))['addon_role']);

        try {
            $menu->saveCategory($kulfi, $form + ['addon_role' => 'topping'], $ownerId);
            self::fail('Expected a ValidationException');
        } catch (ValidationException $e) {
            self::assertSame('menu.error.addon_role', $e->errors['addon_role']);
        }
    }

    // ---------- what people see ----------

    public function testBillsAndTicketsShowTheAddonUnderItsLine(): void
    {
        Lang::set('en');
        $order = $this->counterBill([$this->plate(), $this->shakeWithScoop()]);

        self::assertSame(
            ['1 × Vanilla (Half)', '+ Gulkand (Half) · same plate', '1 × Badam Shake (Full)', '+ Scoop: Vanilla'],
            array_map('order_line_text', $order['items'])
        );
        $bill = BillFormatter::fromOrder($order);
        self::assertSame(
            [['वॅनिला (हाफ)', false], ['+ गुलकंद (हाफ) · एकाच प्लेटमध्ये', true], ['बदाम शेक (फुल)', false], ['+ स्कूप: वॅनिला', true]],
            array_map(static fn (array $l): array => [$l['name'], $l['addon']], $bill['lines'])
        );
    }

    public function testTableBillKeepsEachAddonUnderItsLine(): void
    {
        $token = (string) $this->db()->query("SELECT qr_token FROM dining_tables WHERE code = 'T4'")->fetchColumn();
        $order = fn (array $lines) => $this->orders->placeTableOrder([
            'table_token' => $token, 'order_key' => bin2hex(random_bytes(16)), 'name' => 'Asha',
            'mobile' => '9876543210', 'note' => '', 'lines' => $lines,
        ], $this->now);
        $first = $order([$this->shakeWithScoop(), ['variant_id' => $this->variant('Badam Shake', 'Full'), 'qty' => 1]]);
        $order([$this->shakeWithScoop(2)]);

        $lines = (new TableService($this->db()))->combinedLines((int) $first['table_session_id']);
        self::assertSame(
            [['बदाम शेक (फुल) / Badam Shake (Full)', '3.00', null], ['वॅनिला / Vanilla', '3.00', 'scoop'], ['बदाम शेक (फुल) / Badam Shake (Full)', '1.00', null]],
            array_map(static fn (array $l): array => [$l['item_name'], $l['qty'], $l['addon']], $lines)
        );
        self::assertSame('45.00', $lines[1]['line_total']);
    }

    public function testReportsCountEveryFlavour(): void
    {
        $this->counterBill([$this->plate(), $this->shakeWithScoop()]);

        $sold = [];
        foreach ((new ReportService($this->db()))->itemSales($this->now, $this->now) as $row) {
            $sold[$row['name_en'] . ' ' . $row['label_en']] = $row['qty'];
        }
        self::assertSame('2.00', $sold['Vanilla Half']); // the plate's Vanilla + the scoop
        self::assertSame('1.00', $sold['Gulkand Half']);
        self::assertSame('1.00', $sold['Badam Shake Full']);
    }
}
