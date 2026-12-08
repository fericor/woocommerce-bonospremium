<?php
if (!function_exists('bp_recarga_credito_visible')) {
    /** Interruptor del formulario de recarga de credito (opcion bp_recarga_credito_visible). */
    function bp_recarga_credito_visible() {
        return get_option('bp_recarga_credito_visible', '1') !== '0';
    }
}


/**
 * Tarjetas regalo BonosPremium
 * - Genera un código al completarse un pedido de un producto de la categoría
 *   `tarjeta-regalo` (o con meta `_bp_tarjeta_regalo`).
 * - Caducidad: 12 meses desde la compra.
 * - Canje en Mi cuenta -> Tarjetas regalo: abona el importe como crédito.
 */
if (!defined('ABSPATH')) { exit; }

function bp_tarjetas_tabla() {
    global $wpdb;
    return $wpdb->prefix . 'tarjetas_regalo';
}

/** Meses de validez de una tarjeta. Editable desde el CRM (por defecto 12 = un ano). */
function bp_tarjetas_meses() {
    return max(1, (int) get_option('bp_tarjetas_meses', 12));
}

/** Aviso de caducidad que se muestra en Mi cuenta. Editable desde el CRM. */
function bp_tarjetas_aviso() {
    $txt = trim((string) get_option('bp_tarjetas_aviso', ''));
    if ($txt !== '') { return $txt; }
    $m = bp_tarjetas_meses();
    if ($m === 12) {
        return 'Las tarjetas regalo tienen un año de caducidad desde la fecha de compra.';
    }
    return 'Las tarjetas regalo caducan a los ' . $m . ' meses desde la fecha de compra.';
}

function bp_tarjetas_instalar() {
    if (get_option('bp_tarjetas_tabla_ok')) { return; }
    global $wpdb;
    $t = bp_tarjetas_tabla();
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta("CREATE TABLE {$t} (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        codigo varchar(32) NOT NULL,
        importe decimal(10,2) NOT NULL,
        estado varchar(20) NOT NULL DEFAULT 'disponible',
        fecha_caducidad date NOT NULL,
        order_id bigint(20) DEFAULT NULL,
        product_id bigint(20) DEFAULT NULL,
        comprador_user_id bigint(20) DEFAULT NULL,
        comprador_email varchar(190) DEFAULT NULL,
        canjeada_por bigint(20) DEFAULT NULL,
        fecha_canje datetime DEFAULT NULL,
        fecha_creacion timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY  (id),
        UNIQUE KEY codigo (codigo),
        KEY estado (estado)
    ) " . $wpdb->get_charset_collate() . ";");
    update_option('bp_tarjetas_tabla_ok', 1);
}
add_action('init', 'bp_tarjetas_instalar', 5);

// ---------- Endpoint en Mi cuenta ----------
/**
 * Interruptor de visibilidad en la tienda.
 * 0 = oculto (por defecto): no se registra el endpoint ni el menú de Mi cuenta.
 * 1 = visible. Al activarlo hay que refrescar los enlaces permanentes (se hace solo).
 */
function bp_tarjetas_visible() {
    return (bool)get_option('bp_tarjetas_visible', 0);
}

function bp_tarjetas_endpoint() {
    if (!bp_tarjetas_visible()) { return; }
    add_rewrite_endpoint('tarjetas-regalo', EP_ROOT | EP_PAGES);
    if (!get_option('bp_tarjetas_rewrite_ok')) {
        flush_rewrite_rules(false);
        update_option('bp_tarjetas_rewrite_ok', 1);
    }
}
add_action('init', 'bp_tarjetas_endpoint', 6);

function bp_tarjetas_menu($items) {
    if (!bp_tarjetas_visible()) { return $items; }
    $nuevo = [];
    $metido = false;
    foreach ($items as $k => $v) {
        $nuevo[$k] = $v;
        if (!$metido && in_array($k, ['credito-bonospremium', 'orders'], true)) {
            $nuevo['tarjetas-regalo'] = 'Tarjetas regalo';
            $metido = true;
        }
    }
    if (!$metido) { $nuevo['tarjetas-regalo'] = 'Tarjetas regalo'; }
    return $nuevo;
}
add_filter('woocommerce_account_menu_items', 'bp_tarjetas_menu');

function bp_tarjeta_codigo() {
    $abc = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $out = '';
    for ($i = 0; $i < 12; $i++) {
        $out .= $abc[random_int(0, strlen($abc) - 1)];
    }
    return 'BP-' . substr($out, 0, 4) . '-' . substr($out, 4, 4) . '-' . substr($out, 8, 4);
}

function bp_es_producto_tarjeta($product_id) {
    if (get_post_meta($product_id, '_bp_tarjeta_regalo', true)) { return true; }
    return has_term('tarjeta-regalo', 'product_cat', $product_id);
}

// ---------- Generación al completar el pedido ----------
// Crea las tarjetas del pedido (idempotente) y las devuelve. NO envía email:
// su PDF lo genera crearPdf() con el numero de tarjeta en lugar del codigo.
function bp_generar_tarjetas_pedido($order_id) {
    try {
        $order = wc_get_order($order_id);
        if (!$order) { return []; }
        global $wpdb;
        $t = bp_tarjetas_tabla();

        if (get_post_meta($order_id, '_bp_tarjetas_generadas', true)) {
            $rows = $wpdb->get_results($wpdb->prepare("SELECT codigo, importe, fecha_caducidad, product_id FROM {$t} WHERE order_id = %d ORDER BY id ASC", $order_id));
            $out = [];
            foreach ($rows as $r) { $out[] = ['codigo' => $r->codigo, 'importe' => (float)$r->importe, 'caducidad' => $r->fecha_caducidad, 'product_id' => (int)$r->product_id]; }
            return $out;
        }

        $creadas = [];
        foreach ($order->get_items() as $item) {
            $pid = $item->get_product_id();
            if (!bp_es_producto_tarjeta($pid)) { continue; }
            $importe = (float)get_post_meta($pid, '_bp_tarjeta_importe', true);
            if ($importe <= 0) {
                $prod = wc_get_product($pid);
                $importe = $prod ? (float)$prod->get_price() : 0;
            }
            if ($importe <= 0) { continue; }
            $cantidad = max(1, (int)$item->get_quantity());
            for ($i = 0; $i < $cantidad; $i++) {
                $codigo = bp_tarjeta_codigo();
                $caducidad = date('Y-m-d', strtotime('+' . bp_tarjetas_meses() . ' months'));
                $ok = $wpdb->insert($t, [
                    'codigo' => $codigo, 'importe' => $importe, 'estado' => 'disponible',
                    'fecha_caducidad' => $caducidad, 'order_id' => $order_id, 'product_id' => $pid,
                    'comprador_user_id' => (int)$order->get_customer_id(),
                    'comprador_email' => $order->get_billing_email(),
                ]);
                if ($ok) { $creadas[] = ['codigo' => $codigo, 'importe' => $importe, 'caducidad' => $caducidad, 'product_id' => (int)$pid]; }
            }
        }
        if ($creadas) { update_post_meta($order_id, '_bp_tarjetas_generadas', 1); }
        return $creadas;
    } catch (Throwable $e) {
        error_log('bp_generar_tarjetas_pedido: ' . $e->getMessage());
        return [];
    }
}

// Red de seguridad: pedidos que llegan a "procesando" sin pasar por el email del pedido.
// Si las tarjetas ya las generó el flujo normal, no manda nada (un solo email).
function bp_tarjetas_al_procesar($order_id, $from = '', $to = '') {
    try {
        if ($to && !in_array($to, ['processing', 'completed'], true)) { return; }
        $antes = (bool)get_post_meta($order_id, '_bp_tarjetas_generadas', true);
        $tarjetas = bp_generar_tarjetas_pedido($order_id);
        if ($antes || !$tarjetas) { return; }
        $order = wc_get_order($order_id);
        $to = $order ? $order->get_billing_email() : '';
        if (!$to) { return; }
        $lineas = '';
        foreach ($tarjetas as $c) {
            $lineas .= '<li><strong>' . esc_html($c['codigo']) . '</strong> &mdash; ' . number_format($c['importe'], 2, ',', '.') . ' &euro; &middot; caduca el ' . date('d/m/Y', strtotime($c['caducidad'])) . '</li>';
        }
        $cuerpo = '<p>Gracias por tu compra. Ya puedes canjear tus tarjetas regalo:</p><ul>' . $lineas . '</ul>'
                . '<p>Entra en <a href="' . esc_url(wc_get_account_endpoint_url('tarjetas-regalo')) . '">Mi cuenta &rarr; Tarjetas regalo</a> e introduce el c&oacute;digo.</p>'
                . '<p style="font-size:13px;color:#6b7280">' . esc_html(bp_tarjetas_aviso()) . '</p>';
        wp_mail($to, 'Tus tarjetas regalo de BonosPremium', $cuerpo, ['Content-Type: text/html; charset=UTF-8']);
    } catch (Throwable $e) {
        error_log('bp_tarjetas_al_procesar: ' . $e->getMessage());
    }
}
// Prioridad 99: después de bonospremium_payment_complete (10), que ya generó
// las tarjetas y mandó el email del pedido con su PDF. Solo actúa si no lo hizo.
add_action('woocommerce_order_status_changed', 'bp_tarjetas_al_procesar', 99, 3);

// ---------- Canje ----------
function bp_tarjeta_canjear($user_id, $codigo) {
    global $wpdb;
    $t = bp_tarjetas_tabla();
    $codigo = strtoupper(preg_replace('/\s+/', '', (string)$codigo));
    if ($codigo === '') { return new WP_Error('vacio', 'Introduce un código.'); }
    $tarjeta = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t} WHERE codigo = %s LIMIT 1", $codigo));
    if (!$tarjeta) { return new WP_Error('no_existe', 'Ese código no existe.'); }
    if ($tarjeta->estado !== 'disponible') { return new WP_Error('usada', 'Esa tarjeta ya se ha canjeado.'); }
    if (strtotime($tarjeta->fecha_caducidad) < strtotime(current_time('Y-m-d'))) {
        return new WP_Error('caducada', 'La tarjeta ha caducado.');
    }
    $saldo_antes = (float)$wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(saldo),0) FROM {$wpdb->prefix}usuario_creditos WHERE user_id = %d", $user_id));
    $wpdb->insert($wpdb->prefix . 'usuario_creditos', [
        'user_id' => $user_id, 'saldo' => $tarjeta->importe,
        'concepto' => 'Tarjeta regalo ' . $tarjeta->codigo,
        'fecha_caducidad' => $tarjeta->fecha_caducidad,
    ]);
    $wpdb->insert($wpdb->prefix . 'credito_transacciones', [
        'user_id' => $user_id, 'tipo' => 'credito', 'monto' => $tarjeta->importe,
        'saldo_anterior' => $saldo_antes, 'saldo_nuevo' => $saldo_antes + (float)$tarjeta->importe,
        'descripcion' => 'Canje tarjeta regalo ' . $tarjeta->codigo,
        'fecha_caducidad' => $tarjeta->fecha_caducidad,
    ]);
    $wpdb->update($t, ['estado' => 'canjeada', 'canjeada_por' => $user_id, 'fecha_canje' => current_time('mysql')], ['id' => $tarjeta->id]);
    return $tarjeta;
}

function bp_tarjeta_handler() {
    if (!is_user_logged_in() || empty($_POST['bp_canjear_tarjeta'])) { return; }
    if (!isset($_POST['bp_tarjeta_nonce']) || !wp_verify_nonce($_POST['bp_tarjeta_nonce'], 'bp_canjear_tarjeta')) {
        wc_add_notice('No se pudo validar la petición.', 'error');
        return;
    }
    $res = bp_tarjeta_canjear(get_current_user_id(), wp_unslash($_POST['bp_tarjeta_codigo'] ?? ''));
    if (is_wp_error($res)) {
        wc_add_notice($res->get_error_message(), 'error');
    } else {
        wc_add_notice('Tarjeta añadida: ' . number_format((float)$res->importe, 2, ',', '.') . ' € de crédito hasta el ' . date('d/m/Y', strtotime($res->fecha_caducidad)) . '.', 'success');
    }
    wp_safe_redirect(wc_get_account_endpoint_url('tarjetas-regalo'));
    exit;
}
add_action('template_redirect', 'bp_tarjeta_handler');

// ---------- Contenido del endpoint ----------
function bp_tarjeta_render() {
    global $wpdb;
    $uid = get_current_user_id();
    $t = bp_tarjetas_tabla();
    $tarjetas = $wpdb->get_results($wpdb->prepare("SELECT codigo, importe, estado, fecha_caducidad, fecha_canje FROM {$t} WHERE comprador_user_id = %d OR canjeada_por = %d ORDER BY id DESC LIMIT 50", $uid, $uid));
    if (function_exists('wc_print_notices')) { wc_print_notices(); }
    ?>
    <div class="bp-tarjetas-regalo" style="max-width:640px">
        <h3 style="font-size:1.05rem;font-weight:700;margin-bottom:.35rem">Canjear una tarjeta regalo</h3>
        <p style="font-size:.85rem;color:#6b7280;margin-bottom:.5rem">Introduce el código que recibiste por email. El importe se añadirá a tu crédito con la fecha de caducidad de la tarjeta.</p>
        <p style="font-size:.8rem;color:#9ca3af;margin-bottom:1rem"><?php echo esc_html(bp_tarjetas_aviso()); ?></p>
        <form method="post" style="display:flex;gap:.5rem;flex-wrap:wrap;margin-bottom:1.5rem">
            <?php wp_nonce_field('bp_canjear_tarjeta', 'bp_tarjeta_nonce'); ?>
            <input type="text" name="bp_tarjeta_codigo" placeholder="BP-XXXX-XXXX-XXXX" required
                   style="flex:1;min-width:220px;padding:.65rem .8rem;border:1px solid #e5e7eb;border-radius:.6rem;font-size:.9rem;text-transform:uppercase">
            <button type="submit" name="bp_canjear_tarjeta" value="1"
                    style="padding:.65rem 1.1rem;border:0;border-radius:.6rem;background:#009cdc;color:#fff;font-weight:700;font-size:.9rem;cursor:pointer">
                Añadir saldo
            </button>
        </form>
        <?php if ($tarjetas): ?>
        <h4 style="font-size:.95rem;font-weight:700;margin-bottom:.5rem">Tus tarjetas</h4>
        <table style="width:100%;font-size:.85rem;border-collapse:collapse">
            <thead><tr style="text-align:left;color:#9ca3af;font-size:.7rem;text-transform:uppercase">
                <th style="padding:.4rem 0">Código</th><th>Importe</th><th>Caducidad</th><th>Estado</th>
            </tr></thead>
            <tbody>
            <?php foreach ($tarjetas as $tj):
                $caducada = strtotime($tj->fecha_caducidad) < strtotime(current_time('Y-m-d'));
                $estado = $tj->estado === 'canjeada' ? 'Canjeada' : ($caducada ? 'Caducada' : 'Disponible');
            ?>
                <tr style="border-top:1px solid #f3f4f6">
                    <td style="padding:.5rem 0;font-weight:600"><?php echo esc_html($tj->codigo); ?></td>
                    <td><?php echo number_format((float)$tj->importe, 2, ',', '.'); ?> €</td>
                    <td><?php echo date('d/m/Y', strtotime($tj->fecha_caducidad)); ?></td>
                    <td><?php echo esc_html($estado); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
    <?php
}
add_action('woocommerce_account_tarjetas-regalo_endpoint', 'bp_tarjeta_render');
