<?php

namespace App\Services\Inventory;

use App\Models\Tenant\AuditLog;
use App\Models\Tenant\Branch;
use App\Models\Tenant\Brand;
use App\Models\Tenant\Category;
use App\Models\Tenant\Company;
use App\Models\Tenant\Product;
use App\Models\Tenant\TaxGroup;
use App\Models\Tenant\Unit;
use App\Models\Tenant\User;
use App\Support\ApiException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Products from an Excel file, one row for each product and unit. Rows with the same SKU, or without a SKU the same name, are one product.
 * A product that exists already is changed: empty cells leave its values as they are, and its other units stay.
 */
class ProductImport
{
    public const COLUMNS = [
        'name', 'name_ar', 'sku', 'type', 'category', 'brand', 'tax_group', 'price_includes_tax', 'unit', 'factor', 'selling_price',
        'wholesale_price', 'barcode', 'cost_price', 'reorder_level', 'opening_stock', 'is_active',
    ];

    private const YES = ['yes', 'y', 'true', '1', 'نعم'];

    private const NO = ['no', 'n', 'false', '0', 'لا'];

    private const TYPES = ['stock' => 'stock', 'stock item' => 'stock', 'مخزون' => 'stock', 'صنف مخزون' => 'stock', 'service' => 'service', 'service (no stock)' => 'service', 'خدمة' => 'service'];

    private Collection $units;

    private Collection $taxes;

    /** @var array<string, array{id: ?int, name: string, parent: ?string, tax_group_id: ?int}> by lower-case path, such as "drinks > water" */
    private array $categories = [];

    /** @var array<string, array{id: ?int, name: string}> */
    private array $brands = [];

    /** @var array<string, int> barcode to product */
    private array $barcodes = [];

    /** @var array<int, true> products that have stock history, and those that have some in the branch of the opening stock */
    private array $moved = [];

    private array $movedHere = [];

    public function __construct(private ProductWriter $writer, private StockDocumentService $stock) {}

    /** Says what would happen, without changing anything. */
    public function check(Company $company, ?Branch $branch, array $rows): array
    {
        $plan = $this->plan($company, $branch, $rows);
        $good = array_filter($plan, fn ($p) => ! $p['problems']);
        $new = fn (string $list, string $key) => collect($good)->pluck($key)->filter()->unique()->filter(fn ($path) => ! $this->{$list}[$path]['id'])->map(fn ($path) => $this->label($list, $path))->values();

        return [
            'products' => array_map(fn ($p) => ['rows' => array_column($p['rows'], 'row'), 'new' => ! $p['product']], array_values($good)),
            'problems' => collect($plan)->flatMap(fn ($p) => array_map(fn ($m) => ['row' => $m[0], 'name' => $p['title'], 'message' => $m[1]], $p['problems']))->sortBy('row')->values(),
            'bad_products' => count($plan) - count($good),
            'new_categories' => $new('categories', 'category'), 'new_brands' => $new('brands', 'brand'),
        ];
    }

    /** Saves everything or, when there is a problem, nothing. */
    public function run(User $user, Company $company, ?Branch $branch, array $rows): array
    {
        return DB::transaction(function () use ($user, $company, $branch, $rows) {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ["product-import:$company->id"]);
            $plan = $this->plan($company, $branch, $rows);
            foreach ($plan as $p) {
                if ($p['problems']) {
                    throw new ApiException('import_problem', "Row {$p['problems'][0][0]}: {$p['problems'][0][1]}");
                }
            }
            $opening = [];
            foreach ($plan as $p) {
                $data = $p['data'];
                $data['category_id'] = $p['category'] ? $this->category($company, $p['category']) : $data['category_id'];
                if ($p['brand']) {
                    $data['brand_id'] = $this->brand($company, $p['brand']);
                }
                $product = $p['product'] ?? new Product;
                $before = $p['product'] ? $this->writer->snapshot($product) : null;
                $this->writer->save($product, [...$data, 'company_id' => $company->id]);
                $after = $this->writer->snapshot($product->refresh());
                $changed = $before ? array_flip(array_filter(array_keys($after), fn ($k) => $k !== 'updated_at' && $after[$k] !== ($before[$k] ?? null))) : $after;
                if ($changed) {
                    AuditLog::record($before ? 'updated' : 'created', $product, $before ? array_intersect_key($before, $changed) : null, array_intersect_key($after, $changed), $company->id);
                }
                if ($p['opening']) {
                    $opening[] = ['product_id' => $product->id, 'quantity' => $p['opening'], 'unit_cost' => $data['cost_price']];
                }
            }
            foreach (array_chunk($opening, 300) as $lines) {
                $this->stock->adjust($user, $branch, (string) Str::uuid(), 'opening', $lines, 'Product import');
            }

            return ['created' => count(array_filter($plan, fn ($p) => ! $p['product'])), 'updated' => count(array_filter($plan, fn ($p) => $p['product'])), 'opening' => count($opening)];
        });
    }

    /** @return list<array> one entry for each product, with its problems as [row, message] */
    private function plan(Company $company, ?Branch $branch, array $rows): array
    {
        $rows = array_map(fn ($r) => $this->clean($r), $rows);
        $this->load($company, $branch, $rows);

        // A pack may be written with only the name although the first row of the product has a SKU.
        $skuOf = [];
        foreach ($rows as $r) {
            if ($r['sku'] !== '' && $r['name'] !== '') {
                $skuOf[mb_strtolower($r['name'])][mb_strtolower($r['sku'])] = true;
            }
        }
        $groups = [];
        foreach ($rows as $r) {
            $name = mb_strtolower($r['name']);
            $sku = $r['sku'] !== '' ? mb_strtolower($r['sku']) : (count($skuOf[$name] ?? []) === 1 ? (string) array_key_first($skuOf[$name]) : null);
            $groups[$sku !== null ? "sku:$sku" : ($name !== '' ? "name:$name" : "row:{$r['row']}")][] = $r;
        }
        $found = $this->existing($company, $groups);
        $seen = [];
        $targets = [];

        return array_values(array_map(function (string $key) use ($groups, $found, $branch, &$seen, &$targets) {
            $p = $this->product($groups[$key], $found[$key], $branch, $seen);
            if ($p['product']) {
                if (isset($targets[$p['product']->id])) {
                    $p['problems'][] = [$p['rows'][0]['row'], "This is the same product as row {$targets[$p['product']->id]}."];
                }
                $targets[$p['product']->id] ??= $p['rows'][0]['row'];
            }

            return $p;
        }, array_map(strval(...), array_keys($groups))));
    }

    private function clean(array $r): array
    {
        $out = ['row' => (int) ($r['row'] ?? 0)];
        foreach (self::COLUMNS as $c) {
            $v = $r[$c] ?? '';
            $v = is_bool($v) ? ($v ? 'yes' : 'no') : (is_scalar($v) ? (string) $v : '');
            // Arabic digits, and the invisible characters that come along when text is copied from the web
            $v = strtr($v, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9', "\u{A0}" => ' ', "\u{200B}" => '', "\u{200E}" => '', "\u{200F}" => '', "\u{FEFF}" => '', "\0" => '']);
            $out[$c] = trim(preg_replace('/\s+/u', ' ', mb_scrub($v)));
        }

        return $out;
    }

    private function load(Company $company, ?Branch $branch, array $rows): void
    {
        $this->units = Unit::where(['company_id' => $company->id, 'is_active' => true])->orderBy('id')->get();
        $this->taxes = TaxGroup::where(['company_id' => $company->id, 'is_active' => true])->orderByDesc('rate')->orderBy('id')->get();
        $this->categories = $this->brands = [];
        $all = Category::where('company_id', $company->id)->orderByDesc('is_active')->orderBy('id')->get()->keyBy('id');
        foreach ($all as $c) {
            $path = $c->name;
            for ($up = $c->parent_id; $up && isset($all[$up]); $up = $all[$up]->parent_id) {
                $path = "{$all[$up]->name} > $path";
            }
            $this->categories[mb_strtolower($path)] = ['id' => $c->id, 'name' => $c->name, 'parent' => null, 'tax_group_id' => $c->tax_group_id];
        }
        // The name alone is enough, in English or Arabic, unless another category has it as its full path.
        foreach ($all as $c) {
            foreach (array_filter([$c->name, $c->name_ar]) as $name) {
                $this->categories[mb_strtolower($name)] ??= ['id' => $c->id, 'name' => $c->name, 'parent' => null, 'tax_group_id' => $c->tax_group_id];
            }
        }
        foreach (Brand::where('company_id', $company->id)->orderBy('id')->get() as $b) {
            foreach (array_filter([$b->name, $b->name_ar]) as $name) {
                $this->brands[mb_strtolower($name)] ??= ['id' => $b->id, 'name' => $b->name];
            }
        }
        $this->barcodes = [];
        foreach (array_chunk(array_values(array_unique(array_filter(array_column($rows, 'barcode'), fn ($b) => $b !== ''))), 1000) as $some) {
            $this->barcodes += DB::table('product_units')->where('company_id', $company->id)->whereIn('barcode', $some)->pluck('product_id', 'barcode')->all();
        }
        $history = fn () => DB::table('inventory_movements')->where('company_id', $company->id)->distinct();
        $this->moved = array_fill_keys($history()->pluck('product_id')->all(), true);
        $this->movedHere = $branch ? array_fill_keys($history()->where('branch_id', $branch->id)->pluck('product_id')->all(), true) : [];
    }

    /** The product each group stands for: by SKU, else by barcode, else by name. A text means that it is not clear. */
    private function existing(Company $company, array $groups): array
    {
        $bySku = $byName = $match = [];
        foreach (DB::table('products')->where('company_id', $company->id)->get(['id', 'sku', 'name']) as $p) {
            $bySku[mb_strtolower($p->sku)] = $p->id;
            $byName[mb_strtolower($p->name)][] = $p->id;
        }
        foreach ($groups as $key => $rows) {
            [$kind, $value] = explode(':', (string) $key, 2);
            if ($kind === 'sku') {
                $match[$key] = $bySku[$value] ?? null;

                continue;
            }
            $owners = array_values(array_unique(array_filter(array_map(fn ($r) => $this->barcodes[$r['barcode']] ?? null, $rows))));
            $named = $kind === 'name' ? $byName[$value] ?? [] : [];
            $match[$key] = match (true) {
                count($owners) === 1 => $owners[0],
                count($owners) > 1 => null, // reported with the barcode
                count($named) > 1 => 'You have several products with this name. Add the SKU, so it is clear which one is meant.',
                default => $named[0] ?? null,
            };
        }
        $products = collect(array_chunk(array_filter($match, is_int(...)), 1000))->flatMap(fn ($ids) => Product::with(['units.unit', 'category'])->whereIn('id', $ids)->get())->keyBy('id');

        return array_map(fn ($m) => is_int($m) ? $products[$m] : $m, $match);
    }

    private function product(array $rows, Product|string|null $product, ?Branch $branch, array &$seen): array
    {
        $first = $rows[0]['row'];
        $problems = [];
        $fail = function (int $row, string $message) use (&$problems) {
            $problems[] = [$row, $message];
        };
        if (is_string($product)) {
            $fail($first, $product);
            $product = null;
        }
        // Details of the product may be on any of its rows. The first one that is filled in counts.
        $value = function (string $column) use ($rows): array {
            foreach ($rows as $r) {
                if ($r[$column] !== '') {
                    return [$r[$column], $r['row']];
                }
            }

            return ['', $rows[0]['row']];
        };
        $data = $product ? [...$product->only('name', 'name_ar', 'sku', 'type', 'category_id', 'brand_id', 'tax_group_id', 'price_includes_tax', 'cost_price', 'reorder_level', 'is_active')]
            : ['name' => '', 'name_ar' => null, 'type' => 'stock', 'category_id' => null, 'brand_id' => null, 'tax_group_id' => null, 'price_includes_tax' => true, 'cost_price' => '0', 'reorder_level' => null, 'is_active' => true];

        foreach (['name' => ['Name', 150], 'name_ar' => ['Name (Arabic)', 150], 'sku' => ['SKU', 50]] as $column => [$label, $max]) {
            [$v, $row] = $value($column);
            if (mb_strlen($v) > $max) {
                $fail($row, "\"$label\" is too long. At most $max letters.");
            } elseif ($v !== '' && ! ($column === 'sku' && $product)) {
                $data[$column] = $v;
            }
        }
        if ($data['name'] === '') {
            $fail($first, 'The name is missing.');
        }

        [$v, $row] = $value('type');
        if ($v !== '') {
            $type = self::TYPES[mb_strtolower($v)] ?? null;
            if (! $type) {
                $fail($row, "\"Type\" must be Stock or Service, not \"$v\".");
            } elseif ($product && $type !== $product->type && ($product->system_key || $product->family_id || isset($this->moved[$product->id]))) {
                $fail($row, 'The type of this product cannot change any more.');
            }
            $data['type'] = $type ?? $data['type'];
        }
        foreach (['price_includes_tax' => 'Prices include tax', 'is_active' => 'Active'] as $column => $label) {
            [$v, $row] = $value($column);
            $v = mb_strtolower($v);
            if (in_array($v, self::YES, true) || in_array($v, self::NO, true)) {
                $data[$column] = in_array($v, self::YES, true);
            } elseif ($v !== '') {
                $fail($row, "\"$label\" must be Yes or No, not \"$v\".");
            }
        }

        [$v, $row] = $value('category');
        $category = $v === '' ? null : $this->path($v);
        if ($category) {
            $this->addPath('categories', $category, $v);
            if (collect(explode('>', $v))->contains(fn ($part) => trim($part) === '' || mb_strlen(trim($part)) > 150)) {
                $fail($row, "The category \"$v\" cannot be used.");
            }
        } elseif (! $data['category_id']) {
            $category = array_key_first($this->categories) ?? $this->addPath('categories', 'general', 'General');
        }
        [$v, $row] = $value('brand');
        $brand = $v === '' ? null : mb_strtolower($v);
        if ($brand) {
            $this->addPath('brands', $brand, $v);
            if (mb_strlen($v) > 150) {
                $fail($row, 'The brand is too long. At most 150 letters.');
            }
        }

        [$v, $row] = $value('tax_group');
        if ($v !== '') {
            $tax = $this->tax($v);
            is_string($tax) ? $fail($row, $tax) : $data['tax_group_id'] = $tax;
        } elseif (! $data['tax_group_id']) {
            $data['tax_group_id'] = $this->categories[$category]['tax_group_id'] ?? $this->taxes->first()?->id;
        }

        $number = function (string $text, int $row, string $label, int $places) use ($fail): ?string {
            $n = $this->number($text, $places);
            if ($n === null) {
                $fail($row, "\"$label\" must be a number, not \"$text\".");
            }

            return $n;
        };
        [$v, $row] = $value('cost_price');
        if ($v !== '') {
            $data['cost_price'] = $number($v, $row, 'Cost price', 4) ?? '0';
        }
        [$v, $row] = $value('reorder_level');
        if ($v !== '') {
            $data['reorder_level'] = $number($v, $row, 'Reorder level', 3);
        }

        $data['units'] = $this->packs($rows, $product, $fail, $number, $seen);
        if ($product?->family_id && ! $problems) {
            $same = [...$data, 'category_id' => $category ? $this->categories[$category]['id'] : $data['category_id'], 'brand_id' => $brand ? $this->brands[$brand]['id'] : $data['brand_id']];
            if (ProductWriter::changesFamily($product, $same)) {
                $fail($first, ProductWriter::FAMILY_MESSAGE);
            }
        }

        [$v, $row] = $value('opening_stock');
        $opening = $v === '' ? null : $number($v, $row, 'Opening stock', 3);
        if ($opening !== null && bccomp($opening, '0', 3) > 0) {
            $base = $this->units->firstWhere('id', collect($data['units'])->firstWhere('is_base', true)['unit_id'] ?? 0);
            match (true) {
                $data['type'] !== 'stock' => $fail($row, 'A service has no opening stock.'),
                ! $branch => $fail($row, 'Choose the branch that has the opening stock.'),
                $product && isset($this->movedHere[$product->id]) => $fail($row, 'This product already has stock in this branch. Empty "Opening stock" here, and use Inventory > Adjustments to correct it.'),
                bccomp((string) $data['cost_price'], '0', 4) <= 0 => $fail($row, 'Write the cost price too. Without it the stock is worth nothing and your profit would be wrong.'),
                $base && ! $base->allows_decimals && bccomp($opening, bcadd($opening, '0', 0), 3) !== 0 => $fail($row, "\"Opening stock\" must be a whole number of $base->name."),
                default => null,
            };
        } else {
            $opening = null;
        }

        return ['rows' => $rows, 'title' => $data['name'], 'product' => $product, 'data' => $data, 'category' => $category, 'brand' => $brand, 'opening' => $opening, 'problems' => $problems];
    }

    /** The units of a product after the import. Units it already has and that are not in the file stay as they are. */
    private function packs(array $rows, ?Product $product, callable $fail, callable $number, array &$seen): array
    {
        $packs = $product ? $product->units->mapWithKeys(fn ($u) => [$u->unit_id => ['unit_id' => $u->unit_id, 'is_base' => $u->is_base, 'factor' => $u->getRawOriginal('factor'),
            'selling_price' => $u->getRawOriginal('selling_price'), 'wholesale_price' => $u->getRawOriginal('wholesale_price'), 'barcode' => $u->barcode]])->all() : [];
        $baseId = $product?->units->firstWhere('is_base', true)?->unit_id;
        $lines = [];
        foreach ($rows as $r) {
            $unit = $r['unit'] === '' ? ($baseId ?? $this->units->firstWhere('code', 'PCS')?->id ?? $this->units->first()?->id) : $this->unit($r['unit']);
            if (! $unit) {
                $fail($r['row'], "The unit \"{$r['unit']}\" does not exist. Use one of: ".$this->units->pluck('name')->take(15)->join(', ').'. You can add units in Masters > Units.');

                continue;
            }
            if (isset($lines[$unit])) {
                $fail($r['row'], "This product already has this unit in row {$lines[$unit]['row']}. If it is another product, give each its own SKU or name.");

                continue;
            }
            $factor = $r['factor'] === '' ? null : $number($r['factor'], $r['row'], 'Contains', 6);
            $lines[$unit] = [...$r, 'factor' => $factor === null ? null : bcadd($factor, '0', 6), 'typed' => $r['factor'] !== ''];
        }
        if (! $baseId && $lines) {
            $one = array_filter($lines, fn ($l) => $l['factor'] === '1.000000') ?: array_filter($lines, fn ($l) => ! $l['typed']);
            $baseId = array_key_first($one);
            if (! $baseId) {
                $fail(reset($lines)['row'], 'Add a row for the basic unit, the one stock is counted in, with 1 in "Contains".');

                return [];
            }
        }
        $names = $this->units->pluck('name', 'id');
        foreach ($lines as $id => $l) {
            $old = $packs[$id] ?? null;
            $isBase = $id === $baseId;
            $usual = $this->units->firstWhere('id', $id)?->factor;
            $factor = $l['factor'] ?? $old['factor'] ?? ($isBase ? '1' : ($usual > 1 ? (string) $usual : null));
            if ($isBase && bccomp($factor, '1', 6) !== 0) {
                $fail($l['row'], "\"Contains\" must be 1 for {$names[$id]}, because this product is counted in it.");
            } elseif (! $l['typed'] && $factor === null) {
                $fail($l['row'], "Write in \"Contains\" how many {$names[$baseId]} are in one {$names[$id]}.");
            } elseif ($factor !== null && bccomp($factor, '0', 6) <= 0) {
                $fail($l['row'], '"Contains" must be more than 0.');
            }
            $price = $l['selling_price'] === '' ? ($old['selling_price'] ?? null) : $number($l['selling_price'], $l['row'], 'Selling price', 3);
            if ($l['selling_price'] === '' && $price === null) {
                $fail($l['row'], 'The selling price is missing.');
            }
            $barcode = $l['barcode'] === '' ? ($old['barcode'] ?? null) : $l['barcode'];
            if ($l['barcode'] !== '') {
                $owner = $this->barcodes[$barcode] ?? null;
                if (preg_match('/^\d+([.,]\d+)?e\+?\d+$/i', $barcode)) {
                    $fail($l['row'], "Excel shortened the barcode to \"$barcode\". Set the barcode column to \"Text\" in Excel and enter it again.");
                } elseif (mb_strlen($barcode) > 50) {
                    $fail($l['row'], 'The barcode is too long. At most 50 characters.');
                } elseif (isset($seen[$barcode])) {
                    $fail($l['row'], "The barcode $barcode is also in row {$seen[$barcode]}.");
                } elseif ($owner && $owner !== $product?->id) {
                    $fail($l['row'], "The barcode $barcode belongs to another product.");
                }
                $seen[$barcode] ??= $l['row'];
            }
            $packs[$id] = ['unit_id' => $id, 'is_base' => $isBase, 'factor' => $factor, 'selling_price' => $price,
                'wholesale_price' => $l['wholesale_price'] === '' ? ($old['wholesale_price'] ?? null) : $number($l['wholesale_price'], $l['row'], 'Wholesale price', 3), 'barcode' => $barcode];
        }
        $codes = [];
        foreach ($packs as $id => $pack) {
            if ($pack['barcode'] !== null && isset($codes[$pack['barcode']])) {
                $fail($lines[$id]['row'] ?? $lines[$codes[$pack['barcode']]]['row'] ?? $rows[0]['row'], "The barcode {$pack['barcode']} is used for two units of this product.");
            }
            $codes[$pack['barcode'] ?? ''] ??= $id;
        }
        if (count($packs) > 10) {
            $fail($rows[0]['row'], 'A product can have at most 10 units.');
        }

        return array_values($packs);
    }

    private function unit(string $text): ?int
    {
        $text = mb_strtolower($text);

        return $this->units->first(fn (Unit $u) => in_array($text, [mb_strtolower($u->name), mb_strtolower($u->code), mb_strtolower((string) $u->name_ar)], true))?->id;
    }

    /** By name, or by rate: "15", "15%", and 0.15, which is how Excel stores a cell that shows 15%. */
    private function tax(string $text): int|string
    {
        $lower = mb_strtolower($text);
        if ($named = $this->taxes->first(fn (TaxGroup $g) => in_array($lower, [mb_strtolower($g->name), mb_strtolower((string) $g->name_ar)], true))) {
            return $named->id;
        }
        $rate = $this->number(trim(str_replace('%', '', $text)), 5);
        if ($rate !== null) {
            $same = $this->taxes->filter(fn (TaxGroup $g) => bccomp((string) $g->rate, $rate, 3) === 0);
            if ($same->isEmpty() && ! str_contains($text, '%') && bccomp($rate, '0', 5) > 0 && bccomp($rate, '1', 5) < 0) {
                $same = $this->taxes->filter(fn (TaxGroup $g) => bccomp((string) $g->rate, bcmul($rate, '100', 3), 3) === 0);
            }
            if ($same->count() === 1) {
                return $same->first()->id;
            }
        }

        return "The tax group \"$text\" is not clear. Use one of: ".$this->taxes->pluck('name')->join(', ').'.';
    }

    /** Reads "1,234.5". Returns nothing for text, minus and anything too large. Extra decimals, left over by Excel formulas, are rounded. */
    private function number(string $text, int $places): ?string
    {
        if (preg_match('/^\d{1,3}(,\d{3})+(\.\d+)?$/', $text)) {
            $text = str_replace(',', '', $text);
        }
        if (! preg_match('/^(\d{1,9}(\.\d*)?|\.\d+)$/', $text)) {
            return null;
        }

        return bcadd(rtrim($text, '.'), '0.'.str_repeat('0', $places).'5', $places);
    }

    private function path(string $text): string
    {
        return mb_strtolower(implode(' > ', array_map(trim(...), explode('>', $text))));
    }

    /** Remembers a category or brand that does not exist yet, with the categories above it. */
    private function addPath(string $list, string $key, string $text): string
    {
        if (isset($this->{$list}[$key])) {
            return $key;
        }
        $parts = $list === 'categories' ? array_map(trim(...), explode('>', $text)) : [$text];
        $name = array_pop($parts);
        $parent = $parts ? $this->addPath($list, $this->path(implode('>', $parts)), implode(' > ', $parts)) : null;
        $this->{$list}[$key] = ['id' => null, 'name' => $name, 'parent' => $parent, 'tax_group_id' => null];

        return $key;
    }

    private function label(string $list, string $key): string
    {
        $item = $this->{$list}[$key];

        return ($item['parent'] ?? null) ? $this->label($list, $item['parent'])." > {$item['name']}" : $item['name'];
    }

    private function category(Company $company, string $key): int
    {
        $c = $this->categories[$key];
        if (! $c['id']) {
            $made = Category::create(['company_id' => $company->id, 'name' => $c['name'], 'parent_id' => $c['parent'] ? $this->category($company, $c['parent']) : null]);
            AuditLog::record('created', $made, null, $made->attributesToArray(), $company->id);
            $this->categories[$key]['id'] = $made->id;
        }

        return $this->categories[$key]['id'];
    }

    private function brand(Company $company, string $key): int
    {
        if (! $this->brands[$key]['id']) {
            $made = Brand::create(['company_id' => $company->id, 'name' => $this->brands[$key]['name']]);
            AuditLog::record('created', $made, null, $made->attributesToArray(), $company->id);
            $this->brands[$key]['id'] = $made->id;
        }

        return $this->brands[$key]['id'];
    }
}
