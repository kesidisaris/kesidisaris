<?php
/**
 * Plugin Name:       Woo XLSX Export
 * Description:       Εξαγωγή προϊόντων WooCommerce σε XLSX (τύπος, ID, SKU, τίτλος, περιγραφή, τιμή).
 * Version:           1.0.0
 * Requires at least: 6.5
 * Requires PHP:      8.4
 * Requires Plugins:  woocommerce
 * License:           GPL-2.0-or-later
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

require_once __DIR__ . '/includes/class-wxe-xlsx-writer.php';
require_once __DIR__ . '/includes/class-wxe-exporter.php';

add_action('admin_menu', static function (): void {
    add_submenu_page(
        'edit.php?post_type=product',
        'Εξαγωγή XLSX',
        'Εξαγωγή XLSX',
        'manage_woocommerce',
        'wxe-export',
        'wxe_render_page'
    );
});

function wxe_render_page(): void
{
    ?>
    <div class="wrap">
        <h1>Εξαγωγή προϊόντων σε XLSX</h1>
        <p>Μία γραμμή για κάθε απλό προϊόν και μία γραμμή για κάθε παραλλαγή μεταβλητού προϊόντος.</p>
        <?php if (!class_exists('ZipArchive')) : ?>
            <div class="notice notice-error"><p>Λείπει η επέκταση PHP <code>zip</code>. Ζητήστε από τον πάροχο να την ενεργοποιήσει.</p></div>
        <?php endif; ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="wxe_export">
            <?php wp_nonce_field('wxe_export'); ?>
            <p>
                <label>
                    <input type="checkbox" name="include_unpublished" value="1">
                    Να περιληφθούν και τα πρόχειρα, ιδιωτικά, σε αναμονή και ανενεργές παραλλαγές
                </label>
            </p>
            <?php submit_button('Λήψη XLSX'); ?>
        </form>
    </div>
    <?php
}

add_action('admin_post_wxe_export', static function (): void {
    if (!current_user_can('manage_woocommerce')) {
        wp_die('Δεν έχετε δικαίωμα εξαγωγής.', '', ['response' => 403]);
    }
    check_admin_referer('wxe_export');

    if (!function_exists('wc_get_products')) {
        wp_die('Το WooCommerce δεν είναι ενεργό.');
    }
    if (!class_exists('ZipArchive')) {
        wp_die('Λείπει η επέκταση PHP zip.');
    }

    if (function_exists('set_time_limit')) {
        set_time_limit(0);
    }
    wp_raise_memory_limit('admin');

    $file = '';
    try {
        $file = (new WXE_Exporter(!empty($_POST['include_unpublished'])))->export();
    } catch (RuntimeException $e) {
        wp_die(esc_html($e->getMessage()));
    }

    // Τυχόν output άλλων plugins θα χαλούσε το αρχείο.
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    nocache_headers();
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="products-' . wp_date('Y-m-d-His') . '.xlsx"');
    header('Content-Length: ' . filesize($file));
    readfile($file);
    wp_delete_file($file);
    exit;
});
