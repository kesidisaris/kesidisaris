<?php

declare(strict_types=1);

defined('ABSPATH') || exit;

final class WXE_Exporter
{
    private const int BATCH_SIZE = 200;

    public function __construct(private readonly bool $includeUnpublished = false)
    {
    }

    /** Δημιουργεί το XLSX και επιστρέφει τη διαδρομή του προσωρινού αρχείου. */
    public function export(): string
    {
        $writer = new WXE_Xlsx_Writer(
            ['Τύπος', 'ID', 'SKU', 'Τίτλος', 'Περιγραφή', 'Τιμή'],
            [14, 10, 20, 45, 80, 12]
        );

        $page = 1;
        do {
            $products = wc_get_products([
                'status'  => $this->includeUnpublished ? ['publish', 'private', 'draft', 'pending', 'future'] : ['publish'],
                'limit'   => self::BATCH_SIZE,
                'page'    => $page++,
                'orderby' => 'ID',
                'order'   => 'ASC',
            ]);

            foreach ($products as $product) {
                foreach ($this->rows($product) as $row) {
                    $writer->addRow($row);
                }
            }

            // Κρατά τη μνήμη σταθερή σε μεγάλους καταλόγους.
            wp_cache_flush_runtime();
        } while (count($products) === self::BATCH_SIZE);

        return $writer->save();
    }

    /** @return iterable<array{string, int, string, string, string, float|string}> */
    private function rows(WC_Product $product): iterable
    {
        $type = match (true) {
            $product instanceof WC_Product_Variable => 'Μεταβλητό',
            $product instanceof WC_Product_Grouped  => 'Ομαδοποιημένο',
            $product instanceof WC_Product_External => 'Εξωτερικό',
            default                                 => 'Απλό',
        };
        $id          = $product->get_id();
        $title       = $this->plainText($product->get_name());
        $description = $this->plainText($product->get_description());

        $hasVariationRows = false;
        if ($product instanceof WC_Product_Variable) {
            foreach ($product->get_children() as $childId) {
                $variation = wc_get_product($childId);
                if (!$variation || (!$this->includeUnpublished && $variation->get_status() !== 'publish')) {
                    continue;
                }
                $hasVariationRows = true;
                // 'edit': κενό αν η παραλλαγή δεν έχει δικό της SKU (όχι του γονικού).
                yield [$type, $id, (string) $variation->get_sku('edit'), $title, $description, $this->price($variation)];
            }
        }

        if (!$hasVariationRows) {
            $price = $product instanceof WC_Product_Variable ? '' : $this->price($product);
            yield [$type, $id, (string) $product->get_sku(), $title, $description, $price];
        }
    }

    private function price(WC_Product $product): float|string
    {
        $price = $product->get_price();

        return $price === '' ? '' : (float) $price;
    }

    private function plainText(string $html): string
    {
        $html = strip_shortcodes($html);
        $html = preg_replace('~<br\s*/?>|</(p|div|li|h[1-6]|tr)>~i', "$0\n", $html) ?? $html;
        $text = html_entity_decode(wp_strip_all_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return mb_trim(preg_replace("~\s*\n\s*~u", "\n", $text) ?? $text);
    }
}
