<?php
/**
 * Contador de ventas "Quedan N" por bono.
 *
 * - Se activa por producto (simple) o por variación.
 * - Muestra "Quedan N" debajo del precio, en el listado y en la ficha.
 * - N = unidades totales - unidades vendidas (pedidos en estado de venta).
 * - Se recalcula al cambiar el estado de un pedido y al guardar el producto.
 *
 * Productos VARIABLES (cada variación es una venta separada):
 *  - Si el contador está activo en el padre, ese total vale para cada
 *    variación, y cada una descuenta SOLO sus propias ventas.
 *  - El listado muestra el total del padre menos todas las ventas del bono.
 *  - Si una variación tiene su propio total, ese manda sobre el del padre.
 */

if (!defined('ABSPATH')) { exit; }

/* ============================================================
 *  DATOS
 * ============================================================ */

/** Estados de pedido que cuentan como venta. */
function bp_quedan_estados() {
    return apply_filters('bp_quedan_estados', array('wc-processing', 'wc-completed', 'wc-lapsed'));
}

/** Unidades vendidas reales (SQL, tabla lookup de WooCommerce). */
function bp_quedan_vendidos_reales($product_id, $variation_id = 0) {
    global $wpdb;
    $estados = bp_quedan_estados();
    if (!$estados) { return 0; }
    $ph   = implode(',', array_fill(0, count($estados), '%s'));
    $args = array_merge(array((int) $product_id, (int) $variation_id), $estados);
    $sql  = "SELECT COALESCE(SUM(l.product_qty), 0)
               FROM {$wpdb->prefix}wc_order_product_lookup l
               INNER JOIN {$wpdb->prefix}wc_orders o ON o.id = l.order_id
              WHERE l.product_id = %d AND l.variation_id = %d AND o.status IN ($ph)";
    return (int) $wpdb->get_var($wpdb->prepare($sql, $args));
}

/** Unidades vendidas de TODO el bono (todas sus variaciones juntas). */
function bp_quedan_vendidos_bono($product_id) {
    global $wpdb;
    $estados = bp_quedan_estados();
    if (!$estados) { return 0; }
    $ph   = implode(',', array_fill(0, count($estados), '%s'));
    $args = array_merge(array((int) $product_id), $estados);
    $sql  = "SELECT COALESCE(SUM(l.product_qty), 0)
               FROM {$wpdb->prefix}wc_order_product_lookup l
               INNER JOIN {$wpdb->prefix}wc_orders o ON o.id = l.order_id
              WHERE l.product_id = %d AND o.status IN ($ph)";
    return (int) $wpdb->get_var($wpdb->prepare($sql, $args));
}

/** Configuración propia de un producto o variación: array('total'=>N) o null. */
function bp_quedan_propio($id) {
    $id = (int) $id;
    if (!$id || get_post_meta($id, '_bp_quedan_activo', true) !== '1') { return null; }
    $total = (int) get_post_meta($id, '_bp_quedan_total', true);
    if ($total <= 0) { return null; }
    return array('total' => $total);
}

/** Ventas anteriores que no cuentan (para reiniciar el contador a total). */
function bp_quedan_ajuste($id) {
    return max(0, (int) get_post_meta((int) $id, '_bp_quedan_ajuste', true));
}

/** Vendidas cacheadas (recalcula si no hay caché). */
function bp_quedan_vendidos_cacheados($product_id, $variation_id = 0) {
    $id = $variation_id ? (int) $variation_id : (int) $product_id;
    $vendidos = get_post_meta($id, '_bp_quedan_vendidos', true);
    $ts       = (int) get_post_meta($id, '_bp_quedan_ts', true);
    // Sin caché, o con más de 60 s: se recalcula contra la tabla de ventas.
    if ($vendidos === '' || (time() - $ts) > 60) {
        $vendidos = bp_quedan_refrescar($product_id, $variation_id);
    }
    return (int) $vendidos;
}

/** Recalcula y guarda la caché de unidades vendidas. */
function bp_quedan_refrescar($product_id, $variation_id = 0) {
    $id = $variation_id ? (int) $variation_id : (int) $product_id;
    if (!$id) { return 0; }
    // Sin variación = nivel bono: cuentan TODAS las variaciones.
    $vendidos = $variation_id
        ? bp_quedan_vendidos_reales($product_id, $variation_id)
        : bp_quedan_vendidos_bono($product_id);
    update_post_meta($id, '_bp_quedan_vendidos', $vendidos);
    update_post_meta($id, '_bp_quedan_ts', time());
    bp_quedan_limpiar_cache($variation_id ? $product_id : $id);
    return $vendidos;
}

/**
 * Datos a mostrar.
 *  - $variation_id > 0: contador de esa variación (propio o heredado del padre).
 *  - $variation_id = 0 y producto simple: el suyo.
 *  - $variation_id = 0 y producto variable: total del bono (el del padre menos
 *    todas las ventas), o la suma si las variaciones tienen totales propios.
 */
function bp_quedan_datos($product_id, $variation_id = 0) {
    $pid = (int) $product_id;
    $vid = (int) $variation_id;
    if (!$pid) { return null; }

    if ($vid) {
        $propio = bp_quedan_propio($vid);
        $padre  = bp_quedan_propio($pid);
        $cfg    = $propio ? $propio : $padre;
        if (!$cfg) { return null; }
        $vendidos = bp_quedan_vendidos_cacheados($pid, $vid);
        $vendidos = max(0, $vendidos - bp_quedan_ajuste($vid ?: $pid));
        return array(
            'total'    => (int) $cfg['total'],
            'vendidos' => $vendidos,
            'quedan'   => max(0, (int) $cfg['total'] - $vendidos),
        );
    }

    $producto   = function_exists('wc_get_product') ? wc_get_product($pid) : null;
    $esVariable = $producto && $producto->is_type('variable');
    $propio     = bp_quedan_propio($pid);

    if ($esVariable) {
        // 1) Variaciones con total propio: el bono vale la suma.
        $total = 0; $vendidos = 0; $hay = false;
        foreach ($producto->get_children() as $child) {
            if (!bp_quedan_propio($child)) { continue; }
            $hay = true;
            $total += (int) get_post_meta($child, '_bp_quedan_total', true);
            $vendidos += bp_quedan_vendidos_cacheados($pid, $child);
        }
        if ($hay) {
            return array('total' => $total, 'vendidos' => $vendidos, 'quedan' => max(0, $total - $vendidos));
        }
        // 2) Manda el padre: su total menos TODAS las ventas del bono.
        if ($propio) {
            $vendidos = bp_quedan_vendidos_cacheados($pid, 0);
            $vendidos = max(0, $vendidos - bp_quedan_ajuste($pid));
            return array(
                'total'    => (int) $propio['total'],
                'vendidos' => $vendidos,
                'quedan'   => max(0, (int) $propio['total'] - $vendidos),
            );
        }
        return null;
    }

    if (!$propio) { return null; }
    $vendidos = bp_quedan_vendidos_cacheados($pid, 0);
    $vendidos = max(0, $vendidos - bp_quedan_ajuste($pid));
    return array('total' => (int) $propio['total'], 'vendidos' => $vendidos, 'quedan' => max(0, (int) $propio['total'] - $vendidos));
}

/* ============================================================
 *  ACTUALIZACIÓN AUTOMÁTICA
 * ============================================================ */

// Al cambiar el estado de un pedido: recalcula los productos afectados.
add_action('woocommerce_order_status_changed', function ($order_id, $old, $new, $order) {
    $cuentan = bp_quedan_estados();
    if (!in_array('wc-' . $old, $cuentan, true) && !in_array('wc-' . $new, $cuentan, true)) {
        return;
    }
    if (!$order) { $order = wc_get_order($order_id); }
    if (!$order) { return; }
    foreach ($order->get_items() as $item) {
        $pid = $item->get_product_id();
        $vid = $item->get_variation_id();
        bp_quedan_refrescar($pid, $vid);
        bp_quedan_refrescar($pid, 0);   // el padre cuenta todas las ventas del bono
    }
}, 20, 4);

/* Refresco en los momentos en que SÍ se sabe que entra una venta, aunque el
   pedido no pase por un cambio de estado (esta tienda crea pedidos ya en
   «processing» desde el CRM / pasarela). */
function bp_quedan_refrescar_pedido($order_id) {
    $order = wc_get_order($order_id);
    if (!$order) { return; }
    foreach ($order->get_items() as $item) {
        $pid = $item->get_product_id();
        $vid = $item->get_variation_id();
        bp_quedan_refrescar($pid, $vid);
        bp_quedan_refrescar($pid, 0);
    }
}
add_action('woocommerce_new_order', 'bp_quedan_refrescar_pedido', 20, 1);
add_action('woocommerce_payment_complete', 'bp_quedan_refrescar_pedido', 20, 1);
add_action('woocommerce_checkout_order_processed', 'bp_quedan_refrescar_pedido', 20, 1);

/* ============================================================
 *  ADMIN: casilla + total por producto y por variación
 * ============================================================ */

add_action('add_meta_boxes', function () {
    add_meta_box(
        'bp_quedan_box',
        'Contador de ventas («Quedan N»)',
        'bp_quedan_meta_box',
        'product',
        'side',
        'high'
    );
});

function bp_quedan_meta_box($post) {
    wp_nonce_field('bp_quedan_save', 'bp_quedan_nonce');
    $activo   = get_post_meta($post->ID, '_bp_quedan_activo', true) === '1';
    $total    = (int) get_post_meta($post->ID, '_bp_quedan_total', true);
    $vendidos = get_post_meta($post->ID, '_bp_quedan_vendidos', true);
    $producto = function_exists('wc_get_product') ? wc_get_product($post->ID) : null;
    $es_var   = $producto && $producto->is_type('variable');
    ?>
    <p>
        <label>
            <input type="checkbox" name="bp_quedan_activo" value="1" <?php checked($activo); ?> />
            Mostrar «Quedan N» en este bono
        </label>
    </p>
    <p>
        <label for="bp_quedan_total"><strong>Unidades totales</strong></label><br />
        <input type="number" min="1" step="1" id="bp_quedan_total" name="bp_quedan_total"
               value="<?php echo $total > 0 ? esc_attr($total) : ''; ?>" style="width:100%" placeholder="Ej. 100" />
    </p>
    <p style="margin:0 0 8px 0;color:#666;font-size:12px">
        Vendidas: <strong><?php echo $vendidos === '' ? '—' : (int) $vendidos; ?></strong>
        · Ajuste: <strong><?php echo bp_quedan_ajuste($post->ID); ?></strong><br />
        Quedan: <strong><?php
            if ($vendidos === '' || $total <= 0) { echo '—'; }
            else { echo max(0, $total - max(0, (int) $vendidos - bp_quedan_ajuste($post->ID))); }
        ?></strong><br />
        <label style="display:block;margin-top:6px">
            <input type="checkbox" name="bp_quedan_reiniciar" value="1" />
            <strong>Reiniciar contador</strong> (vuelve a <?php echo $total > 0 ? (int) $total : 'las unidades totales'; ?>)
        </label><br />
        Se actualiza solo con cada compra.
        <?php if ($es_var) : ?>
            <br /><br /><strong>Producto con variaciones:</strong> este total vale para cada variación y cada una
            descuenta solo sus propias ventas. Si alguna necesita otro total, ponlo en la pestaña «Variaciones».
        <?php endif; ?>
    </p>
    <?php
}

add_action('save_post_product', function ($post_id) {
    if (!isset($_POST['bp_quedan_nonce']) || !wp_verify_nonce($_POST['bp_quedan_nonce'], 'bp_quedan_save')) { return; }
    if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) { return; }
    if (!current_user_can('edit_post', $post_id)) { return; }

    $activo = !empty($_POST['bp_quedan_activo']) ? '1' : '0';
    $total  = isset($_POST['bp_quedan_total']) ? max(0, (int) $_POST['bp_quedan_total']) : 0;
    update_post_meta($post_id, '_bp_quedan_activo', $activo);
    update_post_meta($post_id, '_bp_quedan_total', $total);
    bp_quedan_refrescar($post_id, 0);
    if (!empty($_POST['bp_quedan_reiniciar'])) {
        // Deja de contar lo vendido hasta ahora
        update_post_meta($post_id, '_bp_quedan_ajuste', bp_quedan_vendidos_bono($post_id));
        bp_quedan_limpiar_cache($post_id);
    }
    $producto = function_exists('wc_get_product') ? wc_get_product($post_id) : null;
    if ($producto && $producto->is_type('variable')) {
        foreach ($producto->get_children() as $vid) { bp_quedan_refrescar($post_id, $vid); }
    }
    bp_quedan_limpiar_cache($post_id);
}, 20);

// Campos por variación (pestaña Variaciones).
add_action('woocommerce_product_after_variable_attributes', function ($loop, $variation_data, $variation) {
    $vid      = $variation->ID;
    $activo   = get_post_meta($vid, '_bp_quedan_activo', true) === '1';
    $total    = (int) get_post_meta($vid, '_bp_quedan_total', true);
    $vendidos  = get_post_meta($vid, '_bp_quedan_vendidos', true);
    $padre_id  = wp_get_post_parent_id($vid);
    $padre_tot = (int) get_post_meta($padre_id, '_bp_quedan_total', true);
    $padre_on  = get_post_meta($padre_id, '_bp_quedan_activo', true) === '1';
    ?>
    <div class="form-row form-row-first">
        <label>
            <input type="checkbox" name="bp_quedan_activo_var[<?php echo (int) $vid; ?>]" value="1" <?php checked($activo); ?> />
            <strong>Contador «Quedan N»</strong>
        </label>
        <span style="display:block;color:#666;font-size:11px">
            Vendidas: <?php echo $vendidos === '' ? '—' : (int) $vendidos; ?> ·
            Ajuste: <?php echo bp_quedan_ajuste($vid); ?> ·
            Quedan: <?php
                $vent_ef = max(0, (int) $vendidos - bp_quedan_ajuste($vid));
                if ($vendidos === '') { echo '—'; }
                elseif ($total > 0) { echo max(0, $total - $vent_ef); }
                elseif ($padre_on && $padre_tot > 0) { echo max(0, $padre_tot - $vent_ef) . ' (total del padre)'; }
                else { echo '—'; }
            ?>
        </span>
        <label style="display:block;font-size:11px;margin-top:4px">
            <input type="checkbox" name="bp_quedan_reiniciar_var[<?php echo (int) $vid; ?>]" value="1" />
            Reiniciar
        </label>
    </div>
    <div class="form-row form-row-last">
        <label>Unidades totales <span style="color:#999">(vacío = las del padre<?php echo ($padre_on && $padre_tot > 0) ? ': ' . (int) $padre_tot : ''; ?>)</span></label>
        <input type="number" min="1" step="1" style="width:100%"
               name="bp_quedan_total_var[<?php echo (int) $vid; ?>]"
               value="<?php echo $total > 0 ? esc_attr($total) : ''; ?>" placeholder="Ej. 100" />
    </div>
    <?php
}, 10, 3);

add_action('woocommerce_save_product_variation', function ($variation_id, $i) {
    if (!current_user_can('edit_post', $variation_id)) { return; }
    $activo = !empty($_POST['bp_quedan_activo_var'][$variation_id]) ? '1' : '0';
    $total  = isset($_POST['bp_quedan_total_var'][$variation_id]) ? max(0, (int) $_POST['bp_quedan_total_var'][$variation_id]) : 0;
    update_post_meta($variation_id, '_bp_quedan_activo', $activo);
    update_post_meta($variation_id, '_bp_quedan_total', $total);
    $parent = wp_get_post_parent_id($variation_id);
    bp_quedan_refrescar($parent, $variation_id);
    if (!empty($_POST['bp_quedan_reiniciar_var'][$variation_id])) {
        update_post_meta($variation_id, '_bp_quedan_ajuste', bp_quedan_vendidos_reales($parent, $variation_id));
        bp_quedan_limpiar_cache($parent);
    }
}, 10, 2);

/* ============================================================
 *  AJAX: números frescos (los pedidos de esta tienda no siempre
 *  pasan por woocommerce_order_status_changed, y las páginas se
 *  sirven cacheadas: el número se lee en vivo al cargar).
 * ============================================================ */

function bp_quedan_ajax() {
    $productos   = array();
    $variaciones = array();

    $ids  = isset($_GET['ids'])  ? array_filter(array_map('intval', explode(',', (string) $_GET['ids'])))  : array();
    $vids = isset($_GET['vids']) ? array_filter(array_map('intval', explode(',', (string) $_GET['vids']))) : array();
    $pid  = isset($_GET['pid'])  ? (int) $_GET['pid'] : 0;

    if ($pid) { $ids[] = $pid; }

    foreach (array_unique($ids) as $id) {
        if (!$id) { continue; }
        $cache = get_transient('bp_qd_' . $id);
        if ($cache === false) {
            $d = bp_quedan_datos($id);
            $cache = ($d && $d['quedan'] > 0) ? (int) $d['quedan'] : 0;
            set_transient('bp_qd_' . $id, $cache, 20);
        }
        if ($cache > 0) { $productos[$id] = (int) $cache; }
    }

    if ($pid && $vids) {
        foreach (array_unique($vids) as $vid) {
            if (!$vid) { continue; }
            $cache = get_transient('bp_qdv_' . $vid);
            if ($cache === false) {
                $d = bp_quedan_datos($pid, $vid);
                $cache = ($d && $d['quedan'] > 0) ? (int) $d['quedan'] : 0;
                set_transient('bp_qdv_' . $vid, $cache, 20);
            }
            if ($cache > 0) { $variaciones[$vid] = (int) $cache; }
        }
    }

    wp_send_json(array('ok' => true, 'productos' => $productos, 'variaciones' => $variaciones));
}
add_action('wp_ajax_bp_quedan', 'bp_quedan_ajax');
add_action('wp_ajax_nopriv_bp_quedan', 'bp_quedan_ajax');

/** Limpia la caché corta (al cambiar un pedido o guardar el producto). */
function bp_quedan_limpiar_cache($product_id) {
    delete_transient('bp_qd_' . (int) $product_id);
    $producto = function_exists('wc_get_product') ? wc_get_product($product_id) : null;
    if ($producto && $producto->is_type('variable')) {
        foreach ($producto->get_children() as $vid) { delete_transient('bp_qdv_' . (int) $vid); }
    }
}

/* ============================================================
 *  FRONT: datos para el JS + assets
 * ============================================================ */

add_action('wp_enqueue_scripts', function () {
    if (!function_exists('wc_get_product')) { return; }
    $base = plugin_dir_url(dirname(__FILE__)) . 'assets/';
    $dir  = plugin_dir_path(dirname(__FILE__)) . 'assets/';
    $ver_css = file_exists($dir . 'css/contador-ventas.css') ? filemtime($dir . 'css/contador-ventas.css') : '1.0';
    $ver_js  = file_exists($dir . 'js/contador-ventas.js') ? filemtime($dir . 'js/contador-ventas.js') : '1.0';
    wp_enqueue_style('bp-contador', $base . 'css/contador-ventas.css', array(), $ver_css);
    wp_enqueue_script('bp-contador', $base . 'js/contador-ventas.js', array('jquery'), $ver_js, true);

    $datos = array(
        'productos'   => array(),
        'variaciones' => array(),
        'producto_id' => 0,
        'texto'       => 'Quedan %d',
        'ajax'        => admin_url('admin-ajax.php'),
    );

    // Productos del listado / página actual
    $ids = array();
    global $wp_query;
    if (!empty($wp_query->posts)) {
        foreach ($wp_query->posts as $p) {
            if (isset($p->post_type) && $p->post_type === 'product') { $ids[] = (int) $p->ID; }
        }
    }
    // Ficha de producto
    if (function_exists('is_product') && is_product()) {
        $pid = get_queried_object_id();
        if ($pid) {
            $ids[] = (int) $pid;
            $datos['producto_id'] = (int) $pid;
            $producto = wc_get_product($pid);
            if ($producto && $producto->is_type('variable')) {
                foreach ($producto->get_children() as $vid) {
                    $d = bp_quedan_datos($pid, $vid);
                    if ($d && $d['quedan'] > 0) { $datos['variaciones'][(int) $vid] = (int) $d['quedan']; }
                }
                // Si varias heredan del padre y ninguna tiene total propio, cada
                // variación baja por sus propias ventas: se envía siempre su número.
            }
        }
    }

    foreach (array_unique($ids) as $pid) {
        $d = bp_quedan_datos($pid);
        if ($d && $d['quedan'] > 0) { $datos['productos'][(int) $pid] = (int) $d['quedan']; }
    }

    wp_localize_script('bp-contador', 'bpQuedan', $datos);
}, 99);
