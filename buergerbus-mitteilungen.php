<?php
/**
 * Plugin Name: Bürgerbus — Fahrplan-Mitteilungen
 * Description: Mitteilungen als Custom Post Type (Label, Typ, Titel, Nachricht, Fußzeile, kein Betrieb), analog zur CSV fahrplan-mitteilungen.
 * Version: 1.7.1
 * Author: Bürgerbus
 * Text Domain: buergerbus-mitteilungen
 * Requires at least: 5.8
 * Update URI: https://github.com/tiptronic/buergerbus-mitteilungen
 */

if (! defined('ABSPATH')) {
    exit;
}

/** GitHub-Repo für Plugin Update Checker (trailing slash). Überschreibbar mit BB_MITTEILUNG_GITHUB_REPO oder Filter bb_mitteilung_github_update_repo. */
if (! defined('BB_MITTEILUNG_GITHUB_REPO_URL')) {
    define('BB_MITTEILUNG_GITHUB_REPO_URL', 'https://github.com/tiptronic/buergerbus-mitteilungen/');
}

define('BB_MITTEILUNG_CPT', 'bb_mitteilung');
define('BB_MITTEILUNG_PREFIX', 'bb_mitteilung_');
/** Option: same JSON shape as fahrplan alerts.json — { "alerts": [ { id, type, title, message, footer?, starts?, until?, noService? } ] }. */
define('BB_FAHRPLAN_ALERTS_OPTION', 'bb_fahrplan_alerts');
/** Last selected Mitteilung (bb_mitteilung post ID) on „Aktuelle Anzeige“; 0 = manual. */
define('BB_FAHRPLAN_LIVE_TEMPLATE_OPTION', 'bb_fahrplan_live_template_id');
/** Basename of active CSV inside uploads import dir (admin upload / pick). */
define('BB_MITTEILUNG_IMPORT_CSV_FILE_OPTION', 'bb_mitteilung_import_csv_basename');
/** Subdirectory under uploads for admin-uploaded import CSVs. */
define('BB_MITTEILUNG_IMPORT_UPLOAD_SUBDIR', 'bb-mitteilungen-import');

if (! defined('BB_MITTEILUNG_PLUGIN_FILE')) {
    define('BB_MITTEILUNG_PLUGIN_FILE', __FILE__);
}

require_once dirname(BB_MITTEILUNG_PLUGIN_FILE) . '/includes/update-checker.php';

/**
 * Absolute path to plugin directory (no trailing slash).
 */
function bb_mitteilung_plugin_dir(): string {
    return dirname(BB_MITTEILUNG_PLUGIN_FILE);
}

/**
 * Bundled default CSV (UTF-8, semicolon). Override with filter `bb_mitteilung_default_csv_path`.
 */
function bb_mitteilung_default_csv_path(): string {
    $path = bb_mitteilung_plugin_dir() . '/data/fahrplan-mitteilungen-default.csv';

    return (string) apply_filters('bb_mitteilung_default_csv_path', $path);
}

/**
 * Verzeichnis für hochgeladene Import-CSV (…/uploads/bb-mitteilungen-import/).
 *
 * @return string Absoluter Pfad ohne trailing slash oder leer bei Fehler.
 */
function bb_mitteilung_import_upload_dir(): string {
    $upload = wp_upload_dir();
    if (! empty($upload['error'])) {
        return '';
    }

    return trailingslashit($upload['basedir']) . BB_MITTEILUNG_IMPORT_UPLOAD_SUBDIR;
}

/**
 * Import-Verzeichnis anlegen (inkl. leerer index.html).
 */
function bb_mitteilung_ensure_import_upload_dir(): bool {
    $dir = bb_mitteilung_import_upload_dir();
    if ($dir === '') {
        return false;
    }
    if (! is_dir($dir)) {
        if (! wp_mkdir_p($dir)) {
            return false;
        }
    }
    $guard = trailingslashit($dir) . 'index.html';
    if (! is_file($guard)) {
        file_put_contents($guard, '');
    }

    return is_dir($dir);
}

/**
 * Welche CSV für Import nutzen: gewählte Datei im Upload-Ordner > Plugin-Standard (Filter bb_mitteilung_default_csv_path).
 */
function bb_mitteilung_resolve_import_csv_path(): string {
    $basename = get_option(BB_MITTEILUNG_IMPORT_CSV_FILE_OPTION, '');
    $basename = is_string($basename) ? sanitize_file_name($basename) : '';
    if ($basename !== '' && preg_match('/\.csv$/i', $basename)) {
        $dir = bb_mitteilung_import_upload_dir();
        if ($dir !== '' && is_dir($dir)) {
            $path = trailingslashit($dir) . $basename;
            if (is_readable($path)) {
                $real = realpath($path);

                return $real !== false ? $real : $path;
            }
        }
    }

    return bb_mitteilung_default_csv_path();
}

/**
 * Alle lesbaren CSV-Dateien im Upload-Importordner (sortiert nach Name).
 *
 * @return array<int, array{basename: string, path: string, size: int, mtime: int}>
 */
function bb_mitteilung_list_import_upload_csv_files(): array {
    $dir = bb_mitteilung_import_upload_dir();
    if ($dir === '' || ! is_dir($dir)) {
        return array();
    }
    $list = array();
    foreach (glob(trailingslashit($dir) . '*.csv') as $path) {
        if (! is_readable($path) || ! is_file($path)) {
            continue;
        }
        $list[] = array(
            'basename' => basename($path),
            'path'     => $path,
            'size'     => (int) filesize($path),
            'mtime'    => (int) filemtime($path),
        );
    }
    usort(
        $list,
        static function (array $a, array $b): int {
            return strcasecmp($a['basename'], $b['basename']);
        }
    );

    return $list;
}

/**
 * admin_enqueue_scripts-Hook-Suffix der Seite „Standardvorlagen“.
 */
function bb_mitteilung_standardvorlagen_hook_suffix(): string {
    return (string) get_plugin_page_hookname('bb-mitteilung-standardvorlagen', 'edit.php?post_type=' . BB_MITTEILUNG_CPT);
}

/**
 * WP_Screen für die CSV-Liste (u. a. für WP_List_Table bei AJAX).
 */
function bb_mitteilung_get_standardvorlagen_csv_list_screen(): ?WP_Screen {
    $hook = bb_mitteilung_standardvorlagen_hook_suffix();
    if ($hook === '') {
        return null;
    }

    return WP_Screen::get($hook);
}

/**
 * Markup: leerer Hinweis oder vollständige wp-list-table (wie display()).
 */
function bb_mitteilung_get_standardvorlagen_csv_list_markup(): string {
    $upload_list = bb_mitteilung_list_import_upload_csv_files();
    if ($upload_list === array()) {
        return '<p class="description bb-mitteilung-csv-list-empty">' . esc_html__(
            'Noch keine CSV in diesem Ordner — nutzen Sie „Standardvorlagen hinzufügen“ neben dem Seitentitel.',
            'buergerbus-mitteilungen'
        ) . '</p>';
    }

    $active_base = get_option(BB_MITTEILUNG_IMPORT_CSV_FILE_OPTION, '');
    $active_base = is_string($active_base) ? $active_base : '';

    $default_bn = '';
    foreach ($upload_list as $urow) {
        if ($urow['basename'] === 'fahrplan-mitteilungen-default.csv') {
            $default_bn = $urow['basename'];
            break;
        }
    }
    if ($default_bn === '') {
        $default_bn = $upload_list[0]['basename'];
    }

    $screen = bb_mitteilung_get_standardvorlagen_csv_list_screen();
    if (! $screen instanceof WP_Screen) {
        return '<p class="description">' . esc_html__(
            'Die Dateiliste konnte nicht geladen werden.',
            'buergerbus-mitteilungen'
        ) . '</p>';
    }

    require_once bb_mitteilung_plugin_dir() . '/includes/class-bb-mitteilung-csv-files-list-table.php';

    ob_start();
    $csv_list_table = new BB_Mitteilung_Csv_Files_List_Table($active_base, $default_bn, $screen);
    $csv_list_table->prepare_items();
    $csv_list_table->display();

    return ob_get_clean();
}

/**
 * Liest $_FILES['bb_mitteilung_new_csv'], speichert im Import-Ordner, prüft optional per bb_mitteilung_csv_parse_file().
 *
 * @return string|WP_Error Dateiname (basename) bei Erfolg.
 */
function bb_mitteilung_process_new_csv_upload(bool $validate_structure = true) {
    if (empty($_FILES['bb_mitteilung_new_csv']['tmp_name']) || ! is_uploaded_file($_FILES['bb_mitteilung_new_csv']['tmp_name'])) {
        return new WP_Error('bb_mitteilung_upload', __('Upload fehlgeschlagen.', 'buergerbus-mitteilungen'));
    }

    $ft = wp_check_filetype($_FILES['bb_mitteilung_new_csv']['name'], array('csv' => 'text/csv'));
    if (($ft['ext'] ?? '') !== 'csv') {
        return new WP_Error('bb_mitteilung_upload_ext', __('Nur CSV-Dateien (.csv) sind erlaubt.', 'buergerbus-mitteilungen'));
    }

    if (! bb_mitteilung_ensure_import_upload_dir()) {
        return new WP_Error('bb_mitteilung_upload_dir', __('Import-Ordner konnte nicht angelegt werden.', 'buergerbus-mitteilungen'));
    }

    $dir = bb_mitteilung_import_upload_dir();
    if ($dir === '') {
        return new WP_Error('bb_mitteilung_upload_dir', __('Upload-Verzeichnis nicht verfügbar.', 'buergerbus-mitteilungen'));
    }

    $base = sanitize_file_name($_FILES['bb_mitteilung_new_csv']['name']);
    if ($base === '' || ! preg_match('/\.csv$/i', $base)) {
        $base = ( $base !== '' ? $base : 'import' ) . '.csv';
    }
    $dest = trailingslashit($dir) . $base;
    if (file_exists($dest)) {
        $base = wp_unique_filename($dir, $base);
        $dest = trailingslashit($dir) . $base;
    }

    if (! move_uploaded_file($_FILES['bb_mitteilung_new_csv']['tmp_name'], $dest)) {
        return new WP_Error('bb_mitteilung_upload_move', __('Datei konnte nicht gespeichert werden.', 'buergerbus-mitteilungen'));
    }

    if ($validate_structure) {
        $parsed = bb_mitteilung_csv_parse_file($dest);
        if (is_wp_error($parsed)) {
            wp_delete_file($dest);

            return $parsed;
        }
    }

    update_option(BB_MITTEILUNG_IMPORT_CSV_FILE_OPTION, $base, false);

    return $base;
}

/**
 * Ungefilterter Pfad zur mitgelieferten Standard-CSV im Plugin (nur für Seeding, nicht für Filter bb_mitteilung_default_csv_path).
 */
function bb_mitteilung_bundled_default_csv_source_path(): string {
    return bb_mitteilung_plugin_dir() . '/data/fahrplan-mitteilungen-default.csv';
}

/**
 * Kopiert die Plugin-Standard-CSV nach uploads/…/bb-mitteilungen-import/ (bestehende Datei wird nicht überschrieben).
 * Wenn noch keine aktive Upload-CSV gesetzt ist, wird die Kopie als aktive Importdatei gewählt.
 */
function bb_mitteilung_seed_bundled_import_csv(): bool {
    $src = bb_mitteilung_bundled_default_csv_source_path();
    if (! is_readable($src)) {
        return false;
    }
    if (! bb_mitteilung_ensure_import_upload_dir()) {
        return false;
    }
    $dir = bb_mitteilung_import_upload_dir();
    if ($dir === '') {
        return false;
    }
    $basename = 'fahrplan-mitteilungen-default.csv';
    $dest     = trailingslashit($dir) . $basename;
    if (! is_readable($dest)) {
        if (! copy($src, $dest)) {
            return false;
        }
    }

    $active = get_option(BB_MITTEILUNG_IMPORT_CSV_FILE_OPTION, '');
    $active = is_string($active) ? trim($active) : '';
    if ($active === '' && is_readable($dest)) {
        update_option(BB_MITTEILUNG_IMPORT_CSV_FILE_OPTION, $basename, false);
    }

    return is_readable($dest);
}

function bb_mitteilung_on_plugin_activate(): void {
    bb_mitteilung_seed_bundled_import_csv();
}

/**
 * Nach Updates ohne erneute Aktivierung: fehlende Standard-Kopie nachziehen.
 */
function bb_mitteilung_maybe_seed_bundled_import_csv(): void {
    $dir = bb_mitteilung_import_upload_dir();
    if ($dir === '') {
        return;
    }
    $dest = trailingslashit($dir) . 'fahrplan-mitteilungen-default.csv';
    if (is_readable($dest)) {
        return;
    }
    bb_mitteilung_seed_bundled_import_csv();
}

register_activation_hook(BB_MITTEILUNG_PLUGIN_FILE, 'bb_mitteilung_on_plugin_activate');
add_action('plugins_loaded', 'bb_mitteilung_maybe_seed_bundled_import_csv', 5);

/**
 * Registered meta keys (without prefix in storage we use bb_mitteilung_*).
 */
function bb_mitteilung_meta_keys(): array {
    return array(
        'typ'            => array(
            'type'              => 'string',
            'description'       => 'important | notification | info',
            'single'            => true,
            'sanitize_callback' => 'bb_mitteilung_sanitize_typ',
        ),
        'titel'          => array(
            'type'              => 'string',
            'single'            => true,
            'sanitize_callback' => 'sanitize_text_field',
        ),
        'fusszeile'      => array(
            'type'              => 'string',
            'single'            => true,
            'sanitize_callback' => 'sanitize_text_field',
        ),
        'kein_betrieb'   => array(
            'type'              => 'boolean',
            'single'            => true,
            'sanitize_callback' => 'rest_sanitize_boolean',
        ),
    );
}

function bb_mitteilung_sanitize_typ($value): string {
    $allowed = array('important', 'notification', 'info');
    $value   = is_string($value) ? strtolower(trim($value)) : '';
    return in_array($value, $allowed, true) ? $value : 'important';
}

add_action('init', 'bb_mitteilung_register_cpt');
function bb_mitteilung_register_cpt(): void {
    $labels = array(
        'name'                     => __('Mitteilungen', 'buergerbus-mitteilungen'),
        'singular_name'            => __('Mitteilung', 'buergerbus-mitteilungen'),
        'add_new'                  => __('Hinzufügen', 'buergerbus-mitteilungen'),
        'add_new_item'             => __('Mitteilung hinzufügen', 'buergerbus-mitteilungen'),
        'edit_item'                => __('Mitteilung bearbeiten', 'buergerbus-mitteilungen'),
        'new_item'                 => __('Neue Mitteilung', 'buergerbus-mitteilungen'),
        'view_item'                => __('Mitteilung ansehen', 'buergerbus-mitteilungen'),
        'search_items'             => __('Mitteilungen suchen', 'buergerbus-mitteilungen'),
        'not_found'                => __('Keine Mitteilungen gefunden.', 'buergerbus-mitteilungen'),
        'not_found_in_trash'       => __('Keine Mitteilungen im Papierkorb.', 'buergerbus-mitteilungen'),
        'all_items'                => __('Alle Mitteilungen', 'buergerbus-mitteilungen'),
        'menu_name'                => __('Mitteilungen', 'buergerbus-mitteilungen'),
        'item_published'           => __('Mitteilung veröffentlicht.', 'buergerbus-mitteilungen'),
        'item_scheduled'           => __('Mitteilung geplant.', 'buergerbus-mitteilungen'),
        'item_updated'             => __('Mitteilung aktualisiert.', 'buergerbus-mitteilungen'),
    );

    register_post_type(
        BB_MITTEILUNG_CPT,
        array(
            'labels'              => $labels,
            'public'              => false,
            'publicly_queryable'  => false,
            'show_ui'             => true,
            'show_in_menu'        => true,
            'menu_position'       => 25,
            'menu_icon'           => 'dashicons-megaphone',
            'capability_type'     => 'post',
            'map_meta_cap'        => true,
            'has_archive'         => false,
            'hierarchical'        => false,
            'supports'            => array('title', 'editor', 'revisions'),
            'show_in_rest'        => true,
            'rest_base'           => 'bb-mitteilungen',
            'rewrite'             => false,
        )
    );

    foreach (bb_mitteilung_meta_keys() as $key => $args) {
        register_post_meta(
            BB_MITTEILUNG_CPT,
            BB_MITTEILUNG_PREFIX . $key,
            array_merge(
                $args,
                array(
                    'show_in_rest' => true,
                    // Writes still require edit_post_meta; anon readers get values via REST prepare.
                    'auth_callback' => function ($allowed, $meta_key, $post_id) {
                        return current_user_can('edit_post_meta', $post_id, $meta_key);
                    },
                )
            )
        );
    }
}

/**
 * Map CSV header cell to a canonical key (Label, Typ, Titel, Nachricht, Fußzeile, Kein Betrieb).
 *
 * @return array<string, int> key => column index
 */
function bb_mitteilung_csv_header_indexes(array $header): array {
    $indexes = array();
    foreach ($header as $i => $raw) {
        $name = strtolower(trim((string) $raw, " \t\n\r\0\x0B\xEF\xBB\xBF"));
        if ($name === 'label') {
            $indexes['label'] = $i;
            continue;
        }
        if ($name === 'typ') {
            $indexes['typ'] = $i;
            continue;
        }
        if ($name === 'titel') {
            $indexes['titel'] = $i;
            continue;
        }
        if (str_contains($name, 'nachricht')) {
            $indexes['nachricht'] = $i;
            continue;
        }
        if (
            (str_contains($name, 'fu') && str_contains($name, 'zeile'))
            || str_contains($name, 'fuszeile')
            || str_contains($name, 'fusszeile')
            || str_contains($name, 'fußzeile')
        ) {
            $indexes['fusszeile'] = $i;
            continue;
        }
        if (str_contains($name, 'kein') && str_contains($name, 'betrieb')) {
            $indexes['kein_betrieb'] = $i;
            continue;
        }
    }

    return $indexes;
}

/**
 * @param array<int, string|null> $row
 * @param array<string, int>      $indexes
 * @return array{label: string, typ: string, titel: string, nachricht: string, fusszeile: string, kein_betrieb: bool}
 */
function bb_mitteilung_csv_row_to_record(array $row, array $indexes): array {
    $get = static function (string $key) use ($row, $indexes): string {
        if (! isset($indexes[ $key ])) {
            return '';
        }
        $i = $indexes[ $key ];
        if (! isset($row[ $i ])) {
            return '';
        }

        return (string) $row[ $i ];
    };

    $ja   = strtolower(trim($get('kein_betrieb')));
    $kein = in_array($ja, array('ja', 'yes', '1', 'true', 'wahr', 'y'), true);

    return array(
        'label'        => $get('label'),
        'typ'          => bb_mitteilung_sanitize_typ($get('typ')),
        'titel'        => $get('titel'),
        'nachricht'    => $get('nachricht'),
        'fusszeile'    => $get('fusszeile'),
        'kein_betrieb' => $kein,
    );
}

/**
 * Parse semicolon-separated CSV (Excel-style), including quoted multiline fields.
 *
 * @return array<int, array{label: string, typ: string, titel: string, nachricht: string, fusszeile: string, kein_betrieb: bool}>|WP_Error
 */
function bb_mitteilung_csv_parse_file(string $path) {
    if (! is_readable($path)) {
        return new WP_Error(
            'bb_mitteilung_csv_read',
            sprintf(
                /* translators: %s: filesystem path */
                __('CSV-Datei nicht lesbar: %s', 'buergerbus-mitteilungen'),
                $path
            )
        );
    }

    $fh = fopen($path, 'rb');
    if ($fh === false) {
        return new WP_Error('bb_mitteilung_csv_open', __('Die CSV-Datei konnte nicht geöffnet werden.', 'buergerbus-mitteilungen'));
    }

    $bom = fread($fh, 3);
    if ($bom !== "\xEF\xBB\xBF") {
        rewind($fh);
    }

    $header_line = fgets($fh);
    if ($header_line === false) {
        fclose($fh);

        return new WP_Error('bb_mitteilung_csv_empty', __('Die CSV-Datei ist leer.', 'buergerbus-mitteilungen'));
    }

    $header = str_getcsv(rtrim($header_line, "\r\n"), ';', '"');
    if ($header === false) {
        fclose($fh);

        return new WP_Error('bb_mitteilung_csv_header', __('Die Kopfzeile der CSV ist ungültig.', 'buergerbus-mitteilungen'));
    }

    $indexes = bb_mitteilung_csv_header_indexes($header);
    $need    = array('label', 'typ', 'titel', 'nachricht', 'fusszeile', 'kein_betrieb');
    foreach ($need as $key) {
        if (! isset($indexes[ $key ])) {
            fclose($fh);

            return new WP_Error(
                'bb_mitteilung_csv_cols',
                __('Erwartete Spalten: Label, Typ, Titel, Nachricht, Fußzeile, Kein Betrieb.', 'buergerbus-mitteilungen')
            );
        }
    }

    $records = array();
    while (($row = fgetcsv($fh, 0, ';', '"')) !== false) {
        if (array($row) === array(null)) {
            continue;
        }
        if (count($row) === 1 && ($row[0] === null || trim((string) $row[0]) === '')) {
            continue;
        }
        $records[] = bb_mitteilung_csv_row_to_record($row, $indexes);
    }
    fclose($fh);

    return $records;
}

/**
 * @param array<int, array{label: string, typ: string, titel: string, nachricht: string, fusszeile: string, kein_betrieb: bool}> $records
 * @return array{created: int, deleted: int}|WP_Error
 */
function bb_mitteilung_import_records(array $records, bool $delete_all_first) {
    $deleted = 0;
    if ($delete_all_first) {
        $post_ids = get_posts(
            array(
                'post_type'      => BB_MITTEILUNG_CPT,
                'post_status'    => 'any',
                'posts_per_page' => -1,
                'fields'         => 'ids',
            )
        );
        if (! is_array($post_ids)) {
            $post_ids = array();
        }
        foreach ($post_ids as $pid) {
            $pid = (int) $pid;
            if ($pid <= 0 || ! current_user_can('delete_post', $pid)) {
                return new WP_Error(
                    'bb_mitteilung_cannot_delete',
                    __('Sie dürfen nicht alle vorhandenen Mitteilungen löschen.', 'buergerbus-mitteilungen')
                );
            }
        }
        foreach ($post_ids as $pid) {
            if (wp_delete_post((int) $pid, true)) {
                $deleted++;
            }
        }
    }

    $created = 0;
    foreach ($records as $rec) {
        if (trim($rec['label']) === '') {
            continue;
        }

        $post_id = wp_insert_post(
            array(
                'post_type'    => BB_MITTEILUNG_CPT,
                'post_status'  => 'publish',
                'post_title'   => sanitize_text_field($rec['label']),
                'post_content' => wp_slash($rec['nachricht']),
            ),
            true
        );

        if (is_wp_error($post_id)) {
            return $post_id;
        }

        update_post_meta($post_id, BB_MITTEILUNG_PREFIX . 'typ', $rec['typ']);
        update_post_meta($post_id, BB_MITTEILUNG_PREFIX . 'titel', sanitize_text_field($rec['titel']));
        update_post_meta($post_id, BB_MITTEILUNG_PREFIX . 'fusszeile', sanitize_text_field($rec['fusszeile']));
        if ($rec['kein_betrieb']) {
            update_post_meta($post_id, BB_MITTEILUNG_PREFIX . 'kein_betrieb', true);
        }
        $created++;
    }

    return array(
        'created' => $created,
        'deleted' => $deleted,
    );
}

add_action('admin_menu', 'bb_mitteilung_register_admin_submenus');
function bb_mitteilung_register_admin_submenus(): void {
    add_submenu_page(
        'edit.php?post_type=' . BB_MITTEILUNG_CPT,
        __('Aktuelle Mitteilung', 'buergerbus-mitteilungen'),
        __('Aktuelle Anzeige', 'buergerbus-mitteilungen'),
        'edit_posts',
        'bb-mitteilung-live',
        'bb_mitteilung_render_live_page'
    );
    add_submenu_page(
        'edit.php?post_type=' . BB_MITTEILUNG_CPT,
        __('Standardvorlagen', 'buergerbus-mitteilungen'),
        __('Standardvorlagen', 'buergerbus-mitteilungen'),
        'edit_posts',
        'bb-mitteilung-standardvorlagen',
        'bb_mitteilung_render_standardvorlagen_page'
    );
}

/**
 * AJAX: CSV prüfen, speichern, Markup der Liste zurückgeben.
 */
add_action('wp_ajax_bb_mitteilung_upload_csv', 'bb_mitteilung_ajax_upload_csv');
function bb_mitteilung_ajax_upload_csv(): void {
    if (! current_user_can('edit_posts')) {
        wp_send_json_error(
            array( 'message' => __('Sie haben keine Berechtigung.', 'buergerbus-mitteilungen') ),
            403
        );
    }
    check_ajax_referer('bb_mitteilung_csv_upload', 'nonce');

    bb_mitteilung_ensure_import_upload_dir();

    $result = bb_mitteilung_process_new_csv_upload(true);
    if (is_wp_error($result)) {
        wp_send_json_error(array( 'message' => $result->get_error_message() ));
    }

    wp_send_json_success(
        array(
            'listMarkup' => bb_mitteilung_get_standardvorlagen_csv_list_markup(),
            'basename'   => $result,
        )
    );
}

/**
 * @return string JavaScript (Standardvorlagen: Datei wählen → AJAX → #bb-mitteilung-csv-list-root).
 */
function bb_mitteilung_standardvorlagen_upload_inline_js(): string {
    return <<<'JS'
(function () {
	var input = document.getElementById('bb_mitteilung_new_csv');
	var root = document.getElementById('bb-mitteilung-csv-list-root');
	if (!input || !root || typeof bbMitteilungStd === 'undefined') {
		return;
	}
	input.addEventListener('change', function () {
		if (!input.files || !input.files.length) {
			return;
		}
		var fd = new FormData();
		fd.append('action', 'bb_mitteilung_upload_csv');
		fd.append('nonce', bbMitteilungStd.nonce);
		fd.append('bb_mitteilung_new_csv', input.files[0]);
		root.setAttribute('aria-busy', 'true');
		root.style.opacity = '0.65';
		fetch(bbMitteilungStd.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
			.then(function (r) { return r.json(); })
			.then(function (json) {
				if (!json || !json.success) {
					var msg = (json && json.data && json.data.message) ? json.data.message : bbMitteilungStd.strings.errorGeneric;
					window.alert(msg);
					return;
				}
				root.innerHTML = json.data.listMarkup;
				if (window.wp && wp.a11y && typeof wp.a11y.speak === 'function') {
					wp.a11y.speak(bbMitteilungStd.strings.success, 'polite');
				}
			})
			.catch(function () {
				window.alert(bbMitteilungStd.strings.errorGeneric);
			})
			.finally(function () {
				input.value = '';
				root.style.opacity = '';
				root.removeAttribute('aria-busy');
			});
	});
})();
JS;
}

add_action('admin_enqueue_scripts', 'bb_mitteilung_enqueue_standardvorlagen_assets');
function bb_mitteilung_enqueue_standardvorlagen_assets(string $hook_suffix): void {
    if ($hook_suffix !== bb_mitteilung_standardvorlagen_hook_suffix()) {
        return;
    }
    wp_enqueue_script('wp-a11y');
    wp_register_script(
        'bb-mitteilung-standardvorlagen-upload',
        false,
        array( 'wp-a11y' ),
        '1.7.0',
        true
    );
    wp_localize_script(
        'bb-mitteilung-standardvorlagen-upload',
        'bbMitteilungStd',
        array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce'   => wp_create_nonce('bb_mitteilung_csv_upload'),
            'strings' => array(
                'errorGeneric' => __('Die Anfrage ist fehlgeschlagen.', 'buergerbus-mitteilungen'),
                'success'      => __('Die CSV-Datei wurde geprüft, gespeichert und als aktive Quelle ausgewählt.', 'buergerbus-mitteilungen'),
            ),
        )
    );
    wp_enqueue_script('bb-mitteilung-standardvorlagen-upload');
    wp_add_inline_script(
        'bb-mitteilung-standardvorlagen-upload',
        bb_mitteilung_standardvorlagen_upload_inline_js(),
        'after'
    );
}

add_action('admin_menu', 'bb_mitteilung_reorder_submenu', 100);
function bb_mitteilung_reorder_submenu(): void {
    global $submenu;

    $parent = 'edit.php?post_type=' . BB_MITTEILUNG_CPT;
    if (empty($submenu[ $parent ]) || ! is_array($submenu[ $parent ])) {
        return;
    }

    $live_slug = 'bb-mitteilung-live';
    $csv_slug  = 'bb-mitteilung-standardvorlagen';
    $live_item = null;
    $csv_item  = null;
    $others    = array();

    foreach ($submenu[ $parent ] as $item) {
        if (! is_array($item) || ! isset($item[2])) {
            continue;
        }
        if ($item[2] === $live_slug) {
            $live_item = $item;
            continue;
        }
        if ($item[2] === $csv_slug) {
            $csv_item = $item;
            continue;
        }
        if (isset($item[4]) && is_string($item[4]) && str_contains($item[4], 'wp-menu-separator')) {
            continue;
        }
        $others[] = $item;
    }

    $ordered = array();
    $pos     = 0;

    if ($live_item !== null) {
        $ordered[ $pos++ ] = $live_item;
    }

    $ordered[ $pos++ ] = array(
        '',
        'read',
        'bb-mitteilung-submenu-sep',
        '',
        'wp-menu-separator',
    );

    foreach ($others as $item) {
        $ordered[ $pos++ ] = $item;
    }

    if ($csv_item !== null) {
        $ordered[ $pos++ ] = $csv_item;
    }

    $submenu[ $parent ] = $ordered;
}

function bb_mitteilung_render_standardvorlagen_page(): void {
    if (! current_user_can('edit_posts')) {
        wp_die(esc_html__('Sie haben keine Berechtigung.', 'buergerbus-mitteilungen'));
    }

    bb_mitteilung_ensure_import_upload_dir();

    $ok            = isset($_GET['bb_mitteilung_ok']) && (string) $_GET['bb_mitteilung_ok'] === '1';
    $settings_ok   = isset($_GET['bb_mitteilung_settings_ok']) && (string) $_GET['bb_mitteilung_settings_ok'] === '1';
    $err           = isset($_GET['bb_mitteilung_err']) ? sanitize_text_field(wp_unslash((string) $_GET['bb_mitteilung_err'])) : '';
    $count_c       = isset($_GET['created']) ? (int) $_GET['created'] : 0;
    $count_d       = isset($_GET['deleted']) ? (int) $_GET['deleted'] : 0;
    $import_url    = admin_url('admin-post.php');

    echo '<div class="wrap">';
    echo '<h1 class="wp-heading-inline">' . esc_html__('Standardvorlagen', 'buergerbus-mitteilungen') . '</h1>';
    echo "\n" . '<label for="bb_mitteilung_new_csv" class="page-title-action">' . esc_html__('Standardvorlagen hinzufügen', 'buergerbus-mitteilungen') . '</label>';
    echo "\n" . '<input type="file" id="bb_mitteilung_new_csv" accept=".csv,text/csv" class="screen-reader-text" tabindex="-1" />';
    echo "\n" . '<hr class="wp-header-end" />';

    if ($ok) {
        echo '<div class="notice notice-success is-dismissible"><p>';
        if ($count_d > 0) {
            printf(
                /* translators: 1: deleted count, 2: created count */
                esc_html__('%1$d Einträge gelöscht, %2$d Standardvorlagen importiert.', 'buergerbus-mitteilungen'),
                $count_d,
                $count_c
            );
        } else {
            printf(
                /* translators: %d: created count */
                esc_html__('%d Mitteilungen aus der CSV hinzugefügt.', 'buergerbus-mitteilungen'),
                $count_c
            );
        }
        echo '</p></div>';
    }
    if ($settings_ok) {
        echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('Einstellungen gespeichert.', 'buergerbus-mitteilungen') . '</p></div>';
    }
    if ($err !== '') {
        echo '<div class="notice notice-error"><p>' . esc_html($err) . '</p></div>';
    }

    echo '<p class="description">';
    esc_html_e('Unterstützte Formate: CSV (UTF-8, Semikolon-getrennt)', 'buergerbus-mitteilungen');
    echo '</p>';

    echo '<h2>' . esc_html__('Quelle wählen', 'buergerbus-mitteilungen') . '</h2>';

    echo '<style>
/* Nur Auswahl-Spalte: Core-Styles für sortierbare th (padding am Link) nicht anfassen. */
.wrap .wp-list-table.bb-mitteilung-csv-import.widefat > thead > tr > td.check-column,
.wrap .wp-list-table.bb-mitteilung-csv-import.widefat > tfoot > tr > td.check-column {
  padding-top: 4px;
  padding-bottom: 4px;
  line-height: 1.35;
  vertical-align: middle;
}
.wrap .wp-list-table.bb-mitteilung-csv-import tbody th.check-column,
.wrap .wp-list-table.bb-mitteilung-csv-import tbody td {
  vertical-align: middle;
}
.wrap .wp-list-table.bb-mitteilung-csv-import tbody th.check-column {
  text-align: center;
}
.wrap .wp-list-table.bb-mitteilung-csv-import tbody th.check-column input[type="radio"] {
  margin: 0;
  vertical-align: middle;
}
</style>';

    echo '<form method="post" action="' . esc_url($import_url) . '" enctype="multipart/form-data" class="bb-mitteilung-import-settings">';
    wp_nonce_field('bb_mitteilung_save_import_settings');
    echo '<input type="hidden" name="action" value="bb_mitteilung_save_import_settings" />';

    echo '<table class="form-table" role="presentation">';
    echo '<tr><td colspan="2" style="padding-left:0;padding-right:0;">';
    echo '<div id="bb-mitteilung-csv-list-root">';
    echo bb_mitteilung_get_standardvorlagen_csv_list_markup();
    echo '</div>';

    echo '</td></tr></table>';

    echo '<p class="submit"><button type="submit" class="button button-primary">' . esc_html__('Einstellungen speichern', 'buergerbus-mitteilungen') . '</button></p>';
    echo '</form>';

    $reset_cap = current_user_can('delete_others_posts');

    if ($reset_cap) {
        echo '<h2>' . esc_html__('Zurücksetzen', 'buergerbus-mitteilungen') . '</h2>';
        echo '<p>' . esc_html__('Alle vorhandenen Fahrplan-Mitteilungen unwiderruflich löschen und die Zeilen aus der CSV neu anlegen.', 'buergerbus-mitteilungen') . '</p>';
        echo '<form method="post" action="' . esc_url($import_url) . '" style="margin-bottom:2em;">';
        wp_nonce_field('bb_mitteilung_import_csv');
        echo '<input type="hidden" name="action" value="bb_mitteilung_import_csv" />';
        echo '<input type="hidden" name="bb_mitteilung_import_action" value="reset" />';
        $confirm = esc_js(__('Alle Mitteilungen löschen und Standardvorlagen importieren? Dies kann nicht rückgängig gemacht werden.', 'buergerbus-mitteilungen'));
        echo '<p><button type="submit" class="button button-primary" onclick="return window.confirm(\'' . $confirm . '\');">';
        esc_html_e('Zurücksetzen und Standardvorlagen importieren', 'buergerbus-mitteilungen');
        echo '</button></p>';
        echo '</form>';
    } else {
        echo '<div class="notice notice-warning"><p>';
        esc_html_e('Nur Benutzer mit der Berechtigung „Fremde Beiträge löschen“ können alle Einträge zurücksetzen. Sie können weiterhin nur ergänzen.', 'buergerbus-mitteilungen');
        echo '</p></div>';
    }

    echo '<h2>' . esc_html__('Ergänzen', 'buergerbus-mitteilungen') . '</h2>';
    echo '<p>' . esc_html__('Mitteilungen aus der CSV importieren, ohne bestehende Einträge zu löschen. Bereits vorhandene Labels werden nicht automatisch erkannt — es können Duplikate entstehen.', 'buergerbus-mitteilungen') . '</p>';
    echo '<form method="post" action="' . esc_url($import_url) . '">';
    wp_nonce_field('bb_mitteilung_import_csv');
    echo '<input type="hidden" name="action" value="bb_mitteilung_import_csv" />';
    echo '<input type="hidden" name="bb_mitteilung_import_action" value="append" />';
    echo '<p><button type="submit" class="button">' . esc_html__('Mitteilungen hinzufügen (ohne Löschen)', 'buergerbus-mitteilungen') . '</button></p>';
    echo '</form>';

    echo '</div>';
}

add_action('admin_post_bb_mitteilung_save_import_settings', 'bb_mitteilung_handle_save_import_settings');
function bb_mitteilung_handle_save_import_settings(): void {
    if (! current_user_can('edit_posts')) {
        wp_die(esc_html__('Sie haben keine Berechtigung.', 'buergerbus-mitteilungen'));
    }
    check_admin_referer('bb_mitteilung_save_import_settings');

    $redirect_err = static function (string $msg): void {
        wp_safe_redirect(
            add_query_arg(
                array(
                    'post_type'          => BB_MITTEILUNG_CPT,
                    'page'               => 'bb-mitteilung-standardvorlagen',
                    'bb_mitteilung_err'  => rawurlencode($msg),
                ),
                admin_url('edit.php')
            )
        );
        exit;
    };

    $upload_done = false;
    if (! empty($_FILES['bb_mitteilung_new_csv']['tmp_name'])) {
        $uploaded = bb_mitteilung_process_new_csv_upload(true);
        if (is_wp_error($uploaded)) {
            $redirect_err($uploaded->get_error_message());
        }
        $upload_done = true;
    }

    if (! $upload_done && isset($_POST['bb_mitteilung_active_upload_csv'])) {
        $active = sanitize_file_name(wp_unslash((string) $_POST['bb_mitteilung_active_upload_csv']));
        if ($active === '') {
            update_option(BB_MITTEILUNG_IMPORT_CSV_FILE_OPTION, '', false);
        } else {
            $dir  = bb_mitteilung_import_upload_dir();
            $full = $dir !== '' ? trailingslashit($dir) . $active : '';
            if ($full === '' || ! is_readable($full)) {
                $redirect_err(__('Die gewählte CSV-Datei wurde nicht gefunden.', 'buergerbus-mitteilungen'));
            }
            update_option(BB_MITTEILUNG_IMPORT_CSV_FILE_OPTION, $active, false);
        }
    }

    wp_safe_redirect(
        add_query_arg(
            array(
                'post_type'                 => BB_MITTEILUNG_CPT,
                'page'                      => 'bb-mitteilung-standardvorlagen',
                'bb_mitteilung_settings_ok' => '1',
            ),
            admin_url('edit.php')
        )
    );
    exit;
}

add_action('admin_post_bb_mitteilung_import_csv', 'bb_mitteilung_handle_import_csv_post');
function bb_mitteilung_handle_import_csv_post(): void {
    if (! current_user_can('edit_posts')) {
        wp_die(esc_html__('Sie haben keine Berechtigung.', 'buergerbus-mitteilungen'));
    }
    check_admin_referer('bb_mitteilung_import_csv');

    $action = isset($_POST['bb_mitteilung_import_action']) ? sanitize_key(wp_unslash($_POST['bb_mitteilung_import_action'])) : '';
    $reset  = ($action === 'reset');
    if ($reset && ! current_user_can('delete_others_posts')) {
        wp_die(esc_html__('Zurücksetzen ist nicht erlaubt.', 'buergerbus-mitteilungen'));
    }

    $path = bb_mitteilung_resolve_import_csv_path();
    $data = bb_mitteilung_csv_parse_file($path);
    if (is_wp_error($data)) {
        $redirect = add_query_arg(
            array(
                'post_type'          => BB_MITTEILUNG_CPT,
                'page'               => 'bb-mitteilung-standardvorlagen',
                'bb_mitteilung_err'  => rawurlencode($data->get_error_message()),
            ),
            admin_url('edit.php')
        );
        wp_safe_redirect($redirect);
        exit;
    }

    $result = bb_mitteilung_import_records($data, $reset);
    if (is_wp_error($result)) {
        $redirect = add_query_arg(
            array(
                'post_type'         => BB_MITTEILUNG_CPT,
                'page'              => 'bb-mitteilung-standardvorlagen',
                'bb_mitteilung_err' => rawurlencode($result->get_error_message()),
            ),
            admin_url('edit.php')
        );
        wp_safe_redirect($redirect);
        exit;
    }

    $redirect = add_query_arg(
        array(
            'post_type'           => BB_MITTEILUNG_CPT,
            'page'                => 'bb-mitteilung-standardvorlagen',
            'bb_mitteilung_ok'    => '1',
            'created'             => (string) $result['created'],
            'deleted'             => (string) $result['deleted'],
        ),
        admin_url('edit.php')
    );
    wp_safe_redirect($redirect);
    exit;
}

/**
 * Classic editor (TinyMCE) for „Nachricht“ — no Block Editor for this CPT.
 */
add_filter('use_block_editor_for_post_type', 'bb_mitteilung_disable_block_editor', 10, 2);
function bb_mitteilung_disable_block_editor(bool $use_block_editor, string $post_type): bool {
    if ($post_type === BB_MITTEILUNG_CPT) {
        return false;
    }
    return $use_block_editor;
}

/**
 * Alerts unterstützen kein eingebettetes Medien-Markup: „Medien hinzufügen“ über dem Editor ausblenden.
 */
add_action('current_screen', 'bb_mitteilung_remove_editor_media_button');
function bb_mitteilung_remove_editor_media_button(WP_Screen $screen): void {
    if ($screen->base !== 'post' || $screen->post_type !== BB_MITTEILUNG_CPT) {
        return;
    }
    remove_action('media_buttons', 'media_buttons');
}

/**
 * Classic editor: paste from Excel as plain text (no &lt;table&gt; markup in „Nachricht“).
 */
add_filter('tiny_mce_before_init', 'bb_mitteilung_tinymce_paste_as_text', 20, 2);
function bb_mitteilung_tinymce_paste_as_text(array $init, string $editor_id): array {
    unset($editor_id);
    global $post;
    if ($post instanceof WP_Post && $post->post_type === BB_MITTEILUNG_CPT) {
        $init['paste_as_text'] = true;
    }

    return $init;
}

/**
 * Turn HTML (e.g. Excel paste) into plain text; keep rough line breaks.
 */
function bb_mitteilung_post_content_to_plain(string $html): string {
    if ($html === '') {
        return '';
    }
    $html = str_replace(array("\r\n", "\r"), "\n", $html);
    $html = str_ireplace(array('<br>', '<br/>', '<br />'), "\n", $html);
    $html = preg_replace('/<\/(p|tr|div|h[1-6]|table|tbody|thead)\s*>/i', "\n", $html);
    $html = preg_replace('/<\/(td|th)\s*>/i', ' ', $html);
    $text = wp_strip_all_tags($html, true);
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace('/[ \t]+/u', ' ', $text);
    $text = preg_replace("/\n{3,}/u", "\n\n", $text);

    return trim($text);
}

add_filter('wp_insert_post_data', 'bb_mitteilung_insert_post_plain_content', 10, 2);
function bb_mitteilung_insert_post_plain_content(array $data, array $postarr): array {
    if (($data['post_type'] ?? '') !== BB_MITTEILUNG_CPT) {
        return $data;
    }
    if (empty($data['post_content']) || ! is_string($data['post_content'])) {
        return $data;
    }
    $data['post_content'] = bb_mitteilung_post_content_to_plain($data['post_content']);

    return $data;
}

/**
 * REST: stable consumer shape aligned with fahrplan-mitteilungen CSV columns.
 *
 * List:   GET  /wp/v2/bb-mitteilungen?per_page=100&status=publish
 * Single: GET  /wp/v2/bb-mitteilungen/{id}
 * Optional field filter: ?_fields=id,status,vorlage,title,content
 */
add_action('rest_api_init', 'bb_mitteilung_register_rest_fields');
function bb_mitteilung_register_rest_fields(): void {
    register_rest_field(
        BB_MITTEILUNG_CPT,
        'vorlage',
        array(
            'get_callback' => 'bb_mitteilung_rest_vorlage_get',
            'schema'       => array(
                'description' => __('Mitteilung: Felder wie in der CSV (Label, Typ, Titel, Nachricht, Fußzeile, Kein Betrieb).', 'buergerbus-mitteilungen'),
                'type'        => 'object',
                'context'     => array('view', 'edit'),
                'readonly'    => true,
                'properties'  => array(
                    'label'        => array(
                        'type'        => 'string',
                        'description' => __('CSV-Spalte „Label“ — entspricht dem Beitragstitel.', 'buergerbus-mitteilungen'),
                    ),
                    'typ'          => array(
                        'type' => 'string',
                        'enum' => array('important', 'notification', 'info'),
                    ),
                    'titel'        => array('type' => 'string'),
                    'nachricht'    => array(
                        'type'        => 'string',
                        'description' => __('CSV-Spalte „Nachricht“ — Rohtext aus dem Editor (wie in der Datenbank).', 'buergerbus-mitteilungen'),
                    ),
                    'fusszeile'    => array('type' => 'string'),
                    'kein_betrieb' => array('type' => 'boolean'),
                ),
            ),
        )
    );
}

/**
 * @param array<string,mixed> $data Prepared response data (contains at least id).
 */
function bb_mitteilung_rest_vorlage_get(array $data, string $field_name, WP_REST_Request $request): array {
    unset($field_name, $request);
    $post_id = isset($data['id']) ? (int) $data['id'] : 0;
    $empty   = array(
        'label'        => '',
        'typ'          => 'important',
        'titel'        => '',
        'nachricht'    => '',
        'fusszeile'    => '',
        'kein_betrieb' => false,
    );
    if ($post_id <= 0) {
        return $empty;
    }
    $post = get_post($post_id);
    if (! $post || $post->post_type !== BB_MITTEILUNG_CPT) {
        return $empty;
    }

    $typ = get_post_meta($post_id, BB_MITTEILUNG_PREFIX . 'typ', true);
    $typ = is_string($typ) && $typ !== '' ? bb_mitteilung_sanitize_typ($typ) : 'important';

    return array(
        'label'        => get_the_title($post),
        'typ'          => $typ,
        'titel'        => (string) get_post_meta($post_id, BB_MITTEILUNG_PREFIX . 'titel', true),
        'nachricht'    => $post->post_content,
        'fusszeile'    => (string) get_post_meta($post_id, BB_MITTEILUNG_PREFIX . 'fusszeile', true),
        'kein_betrieb' => (bool) get_post_meta($post_id, BB_MITTEILUNG_PREFIX . 'kein_betrieb', true),
    );
}

add_filter('enter_title_here', 'bb_mitteilung_enter_title', 10, 2);
function bb_mitteilung_enter_title(string $placeholder, WP_Post $post): string {
    if ($post->post_type === BB_MITTEILUNG_CPT) {
        return __('Label (Kurzname, z. B. für Auswahl)', 'buergerbus-mitteilungen');
    }
    return $placeholder;
}

add_action('add_meta_boxes', 'bb_mitteilung_add_meta_boxes');
function bb_mitteilung_add_meta_boxes(): void {
    add_meta_box(
        'bb_mitteilung_details',
        __('Mitteilung', 'buergerbus-mitteilungen'),
        'bb_mitteilung_render_metabox',
        BB_MITTEILUNG_CPT,
        'normal',
        'high'
    );
}

function bb_mitteilung_render_metabox(WP_Post $post): void {
    wp_nonce_field('bb_mitteilung_save', 'bb_mitteilung_nonce');

    $typ          = get_post_meta($post->ID, BB_MITTEILUNG_PREFIX . 'typ', true) ?: 'important';
    $titel        = get_post_meta($post->ID, BB_MITTEILUNG_PREFIX . 'titel', true);
    $fusszeile    = get_post_meta($post->ID, BB_MITTEILUNG_PREFIX . 'fusszeile', true);
    $kein_betrieb = (bool) get_post_meta($post->ID, BB_MITTEILUNG_PREFIX . 'kein_betrieb', true);

    ?>
    <p class="description" style="margin-top:0;">
        <?php esc_html_e('„Nachricht“ bearbeiten Sie im Haupteditor oben. Hier: Typ, Anzeige-Titel, Fußzeile und Kein Betrieb.', 'buergerbus-mitteilungen'); ?>
    </p>
    <table class="form-table" role="presentation">
        <tr>
            <th scope="row"><label for="bb_mitteilung_typ"><?php esc_html_e('Typ', 'buergerbus-mitteilungen'); ?></label></th>
            <td>
                <select name="bb_mitteilung_typ" id="bb_mitteilung_typ">
                    <option value="important" <?php selected($typ, 'important'); ?>><?php esc_html_e('Wichtig (important)', 'buergerbus-mitteilungen'); ?></option>
                    <option value="notification" <?php selected($typ, 'notification'); ?>><?php esc_html_e('Hinweis (notification)', 'buergerbus-mitteilungen'); ?></option>
                    <option value="info" <?php selected($typ, 'info'); ?>><?php esc_html_e('Info (info)', 'buergerbus-mitteilungen'); ?></option>
                </select>
            </td>
        </tr>
        <tr>
            <th scope="row"><label for="bb_mitteilung_titel"><?php esc_html_e('Titel', 'buergerbus-mitteilungen'); ?></label></th>
            <td>
                <input type="text" class="large-text" name="bb_mitteilung_titel" id="bb_mitteilung_titel"
                       value="<?php echo esc_attr($titel); ?>"
                       placeholder="<?php esc_attr_e('z. B. Heute kein Betrieb', 'buergerbus-mitteilungen'); ?>">
            </td>
        </tr>
        <tr>
            <th scope="row"><label for="bb_mitteilung_fusszeile"><?php esc_html_e('Fußzeile', 'buergerbus-mitteilungen'); ?></label></th>
            <td>
                <input type="text" class="large-text" name="bb_mitteilung_fusszeile" id="bb_mitteilung_fusszeile"
                       value="<?php echo esc_attr($fusszeile); ?>"
                       placeholder="<?php esc_attr_e('Optional', 'buergerbus-mitteilungen'); ?>">
            </td>
        </tr>
        <tr>
            <th scope="row"><?php esc_html_e('Kein Betrieb', 'buergerbus-mitteilungen'); ?></th>
            <td>
                <label>
                    <input type="checkbox" name="bb_mitteilung_kein_betrieb" value="1" <?php checked($kein_betrieb); ?>>
                    <?php esc_html_e('Bus fährt nicht (entspricht „ja“ in der CSV)', 'buergerbus-mitteilungen'); ?>
                </label>
            </td>
        </tr>
    </table>
    <?php
}

add_action('save_post_' . BB_MITTEILUNG_CPT, 'bb_mitteilung_save_post', 10, 2);
function bb_mitteilung_save_post(int $post_id, WP_Post $post): void {
    if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
        return;
    }
    if (! isset($_POST['bb_mitteilung_nonce']) || ! wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['bb_mitteilung_nonce'])), 'bb_mitteilung_save')) {
        return;
    }
    if (! current_user_can('edit_post', $post_id)) {
        return;
    }

    $typ = bb_mitteilung_sanitize_typ($_POST['bb_mitteilung_typ'] ?? '');
    update_post_meta($post_id, BB_MITTEILUNG_PREFIX . 'typ', $typ);

    update_post_meta(
        $post_id,
        BB_MITTEILUNG_PREFIX . 'titel',
        sanitize_text_field(wp_unslash($_POST['bb_mitteilung_titel'] ?? ''))
    );
    update_post_meta(
        $post_id,
        BB_MITTEILUNG_PREFIX . 'fusszeile',
        sanitize_text_field(wp_unslash($_POST['bb_mitteilung_fusszeile'] ?? ''))
    );

    $kein = ! empty($_POST['bb_mitteilung_kein_betrieb']);
    if ($kein) {
        update_post_meta($post_id, BB_MITTEILUNG_PREFIX . 'kein_betrieb', true);
    } else {
        delete_post_meta($post_id, BB_MITTEILUNG_PREFIX . 'kein_betrieb');
    }
}

add_filter('manage_' . BB_MITTEILUNG_CPT . '_posts_columns', 'bb_mitteilung_columns');
function bb_mitteilung_columns(array $columns): array {
    $new = array();
    foreach ($columns as $key => $label) {
        $new[ $key ] = $label;
        if ($key === 'title') {
            $new['bb_mitteilung_typ'] = __('Typ', 'buergerbus-mitteilungen');
            $new['bb_mitteilung_titel'] = __('Titel', 'buergerbus-mitteilungen');
        }
    }
    return $new;
}

add_action('manage_' . BB_MITTEILUNG_CPT . '_posts_custom_column', 'bb_mitteilung_column_content', 10, 2);
function bb_mitteilung_column_content(string $column, int $post_id): void {
    if ($column === 'bb_mitteilung_typ') {
        echo esc_html(get_post_meta($post_id, BB_MITTEILUNG_PREFIX . 'typ', true) ?: '—');
    }
    if ($column === 'bb_mitteilung_titel') {
        echo esc_html(get_post_meta($post_id, BB_MITTEILUNG_PREFIX . 'titel', true) ?: '—');
    }
}

// =====================================================================
// Fahrplan „alerts“ — single live Mitteilung (starts / until), REST bb/v1/alerts
// =====================================================================

/**
 * @param array<string, mixed> $item
 * @return array<string, mixed>
 */
function bb_mitteilung_sanitize_fahrplan_alert_item(array $item): array {
    $out = array();
    if (isset($item['id'])) {
        $out['id'] = sanitize_text_field((string) $item['id']);
    }
    $out['type'] = isset($item['type']) ? bb_mitteilung_sanitize_typ((string) $item['type']) : 'important';
    if (! empty($item['title'])) {
        $out['title'] = sanitize_text_field((string) $item['title']);
    }
    if (isset($item['message'])) {
        $out['message'] = sanitize_textarea_field((string) $item['message']);
    }
    if (! empty($item['footer'])) {
        $out['footer'] = sanitize_textarea_field((string) $item['footer']);
    }
    if (! empty($item['starts'])) {
        $out['starts'] = sanitize_text_field((string) $item['starts']);
    }
    if (! empty($item['until'])) {
        $out['until'] = sanitize_text_field((string) $item['until']);
    }
    if (! empty($item['noService'])) {
        $out['noService'] = rest_sanitize_boolean($item['noService']);
    }

    return $out;
}

/**
 * @return array{alerts: array<int, array<string, mixed>>}
 */
function bb_mitteilung_get_fahrplan_alerts_data(): array {
    $raw = get_option(BB_FAHRPLAN_ALERTS_OPTION, null);
    if (! is_array($raw) || ! isset($raw['alerts']) || ! is_array($raw['alerts'])) {
        return array('alerts' => array());
    }
    $clean = array();
    foreach ($raw['alerts'] as $row) {
        if (! is_array($row)) {
            continue;
        }
        $one = bb_mitteilung_sanitize_fahrplan_alert_item($row);
        if (($one['message'] ?? '') !== '') {
            $clean[] = $one;
        }
    }

    return array('alerts' => $clean);
}

/**
 * @param array{alerts: array<int, array<string, mixed>>} $data
 */
function bb_mitteilung_save_fahrplan_alerts_data(array $data): void {
    update_option(BB_FAHRPLAN_ALERTS_OPTION, $data, false);
}

/**
 * Build PWA alert payload from a published Mitteilung (CPT).
 *
 * @return array<string, mixed>|null
 */
function bb_mitteilung_fahrplan_alert_from_template_post(int $post_id) {
    if ($post_id <= 0) {
        return null;
    }
    $post = get_post($post_id);
    if (! $post || $post->post_type !== BB_MITTEILUNG_CPT || $post->post_status !== 'publish') {
        return null;
    }

    $msg = $post->post_content;
    if (trim(wp_strip_all_tags((string) $msg)) === '') {
        return null;
    }

    $typ   = bb_mitteilung_sanitize_typ(get_post_meta($post_id, BB_MITTEILUNG_PREFIX . 'typ', true));
    $titel = (string) get_post_meta($post_id, BB_MITTEILUNG_PREFIX . 'titel', true);
    $fuss  = (string) get_post_meta($post_id, BB_MITTEILUNG_PREFIX . 'fusszeile', true);
    $kein  = (bool) get_post_meta($post_id, BB_MITTEILUNG_PREFIX . 'kein_betrieb', true);

    $alert = array(
        'id'      => 'wp-vorlage-' . $post_id,
        'type'    => $typ,
        'title'   => $titel,
        'message' => $msg,
        'footer'  => $fuss,
    );
    if ($kein) {
        $alert['noService'] = true;
    }

    return $alert;
}

add_action('rest_api_init', 'bb_mitteilung_register_fahrplan_alerts_rest');
function bb_mitteilung_register_fahrplan_alerts_rest(): void {
    register_rest_route(
        'bb/v1',
        '/alerts',
        array(
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => 'bb_mitteilung_rest_get_fahrplan_alerts',
                'permission_callback' => '__return_true',
            ),
            array(
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => 'bb_mitteilung_rest_post_fahrplan_alerts',
                'permission_callback' => static function () {
                    return current_user_can('edit_posts');
                },
            ),
        )
    );
}

/**
 * Public JSON for PWA — same contract as alerts.json.
 */
function bb_mitteilung_rest_get_fahrplan_alerts(WP_REST_Request $request): WP_REST_Response {
    unset($request);

    return rest_ensure_response(bb_mitteilung_get_fahrplan_alerts_data());
}

function bb_mitteilung_rest_post_fahrplan_alerts(WP_REST_Request $request) {
    $body = $request->get_json_params();
    if (! is_array($body) || ! isset($body['alerts']) || ! is_array($body['alerts'])) {
        return new WP_Error(
            'bb_invalid_alerts',
            __('Body must be a JSON object with an "alerts" array.', 'buergerbus-mitteilungen'),
            array('status' => 400)
        );
    }
    if (count($body['alerts']) === 0) {
        bb_mitteilung_save_fahrplan_alerts_data(array('alerts' => array()));

        return rest_ensure_response(bb_mitteilung_get_fahrplan_alerts_data());
    }
    $clean = array();
    foreach ($body['alerts'] as $row) {
        if (! is_array($row)) {
            continue;
        }
        $one = bb_mitteilung_sanitize_fahrplan_alert_item($row);
        if (($one['message'] ?? '') === '') {
            continue;
        }
        $clean[] = $one;
        if (count($clean) >= 5) {
            break;
        }
    }
    bb_mitteilung_save_fahrplan_alerts_data(array('alerts' => $clean));

    return rest_ensure_response(bb_mitteilung_get_fahrplan_alerts_data());
}

add_filter('rest_pre_serve_request', 'bb_mitteilung_cors_bb_v1_alerts', 10, 4);
function bb_mitteilung_cors_bb_v1_alerts($served, $result, $request, $server) {
    unset($result, $server);
    if ($request instanceof WP_REST_Request && $request->get_route() === '/bb/v1/alerts') {
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
        header('Access-Control-Allow-Headers: Authorization, Content-Type, X-WP-Nonce');
    }

    return $served;
}

function bb_mitteilung_render_live_page(): void {
    if (! current_user_can('edit_posts')) {
        wp_die(esc_html__('Sie haben keine Berechtigung.', 'buergerbus-mitteilungen'));
    }

    $data  = bb_mitteilung_get_fahrplan_alerts_data();
    $alert = $data['alerts'][0] ?? null;
    $live  = is_array($alert) && ($alert['message'] ?? '') !== '';

    $selected_tpl = (int) get_option(BB_FAHRPLAN_LIVE_TEMPLATE_OPTION, 0);
    $live_id_str  = $live ? (string) ( $alert['id'] ?? '' ) : '';
    if ($live && $live_id_str !== '' && preg_match('/^wp-vorlage-(\\d+)$/', $live_id_str, $m)) {
        $selected_tpl = (int) $m[1];
    }

    $prefill = null;
    if (! $live && $selected_tpl > 0) {
        $prefill = bb_mitteilung_fahrplan_alert_from_template_post($selected_tpl);
    }

    if ($live) {
        $type      = (string) ( $alert['type'] ?? 'important' );
        $title     = (string) ( $alert['title'] ?? '' );
        $message   = (string) ( $alert['message'] ?? '' );
        $footer    = (string) ( $alert['footer'] ?? '' );
        $starts    = (string) ( $alert['starts'] ?? '' );
        $until     = (string) ( $alert['until'] ?? '' );
        $noService = ! empty($alert['noService']);
    } elseif (is_array($prefill)) {
        $type      = (string) $prefill['type'];
        $title     = (string) $prefill['title'];
        $message   = (string) $prefill['message'];
        $footer    = (string) $prefill['footer'];
        $starts    = '';
        $until     = '';
        $noService = ! empty($prefill['noService']);
    } else {
        $type      = 'important';
        $title     = '';
        $message   = '';
        $footer    = '';
        $starts    = '';
        $until     = '';
        $noService = false;
    }

    $template_posts = get_posts(
        array(
            'post_type'      => BB_MITTEILUNG_CPT,
            'post_status'    => 'publish',
            'posts_per_page' => -1,
            'orderby'        => 'title',
            'order'          => 'ASC',
        )
    );

    $templates_for_js = array();
    foreach ($template_posts as $p) {
        $tid = (int) $p->ID;
        $row = bb_mitteilung_fahrplan_alert_from_template_post($tid);
        if ($row === null) {
            continue;
        }
        $templates_for_js[ (string) $tid ] = array(
            'type'      => $row['type'],
            'title'     => $row['title'],
            'message'   => $row['message'],
            'footer'    => $row['footer'],
            'noService' => ! empty($row['noService']),
        );
    }

    $saved    = isset($_GET['bb_live_saved']) && (string) $_GET['bb_live_saved'] === '1';
    $errg     = isset($_GET['bb_live_error']) ? sanitize_text_field(wp_unslash((string) $_GET['bb_live_error'])) : '';
    $tpl_saved = isset($_GET['bb_tpl_saved']) && (string) $_GET['bb_tpl_saved'] === '1';
    $tpl_new   = isset($_GET['bb_tpl_new']) && (string) $_GET['bb_tpl_new'] === '1';
    $tpl_err   = isset($_GET['bb_tpl_error']) ? sanitize_text_field(wp_unslash((string) $_GET['bb_tpl_error'])) : '';

    $rest_url = esc_url_raw(rest_url('bb/v1/alerts'));

    $manual_snapshot = wp_json_encode(
        array(
            'type'      => $type,
            'title'     => $title,
            'message'   => $message,
            'footer'    => $footer,
            'noService' => $noService,
        ),
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
    );
    if (! is_string($manual_snapshot)) {
        $manual_snapshot = '{}';
    }

    echo '<div class="wrap">';
    echo '<style>
#bb-mitteilung-live-form table.form-table th,
#bb-mitteilung-live-form table.form-table td { padding-top: 6px; padding-bottom: 6px; }
#bb-mitteilung-live-form table.form-table .description { margin-top: 4px; margin-bottom: 0; }
#bb-mitteilung-live-form .bb-live-type-picker { display: flex; flex-wrap: wrap; gap: 8px; align-items: stretch; max-width: 520px; }
#bb-mitteilung-live-form .bb-live-type-picker-spacer { flex: 1 1 24px; min-width: 8px; }
#bb-mitteilung-live-form .bb-live-type-opt {
  flex: 0 0 auto; width: 72px; min-height: 64px; padding: 8px 6px; box-sizing: border-box;
  border: 1px solid #c3c4c7; border-radius: 10px; background: #f6f7f7; cursor: pointer; text-align: center;
  font-size: 12px; line-height: 1.2; color: #1d2327; transition: background .15s, border-color .15s;
}
#bb-mitteilung-live-form .bb-live-type-opt:hover { background: #fff; border-color: #2271b1; }
#bb-mitteilung-live-form .bb-live-type-opt.active { background: #2271b1; border-color: #2271b1; color: #fff; }
#bb-mitteilung-live-form .bb-live-type-opt .bb-live-type-ico { font-size: 22px; line-height: 1.1; display: block; margin-bottom: 4px; }
#bb-mitteilung-live-form #bb_live_no_service_toggle.bb-live-type-opt { width: auto; min-width: 92px; padding-left: 10px; padding-right: 10px; }
#bb-mitteilung-live-form #bb_live_no_service_toggle .bb-live-nosvc-on { display: none; }
#bb-mitteilung-live-form #bb_live_no_service_toggle.active-noservice { background: #dcdcde; border-color: #8c8f94; color: #50575e; }
#bb-mitteilung-live-form #bb_live_no_service_toggle.active-noservice .bb-live-nosvc-on { display: inline; }
#bb-mitteilung-live-form #bb_live_no_service_toggle.active-noservice .bb-live-nosvc-off { display: none; }
.bb-live-preview-section { margin-top: 8px; max-width: 400px; }
.bb-live-preview-section summary { font-weight: 600; cursor: pointer; list-style: none; display: flex; align-items: center; gap: 6px; }
.bb-live-preview-section summary::-webkit-details-marker { display: none; }
.bb-live-preview-section summary::before { content: "▸"; font-size: 1.2rem; transition: transform .2s; }
.bb-live-preview-section details[open] summary::before { transform: rotate(90deg); }
.bb-live-preview-frame {
  margin-top: 8px;
  padding: 8px 0 4px;
  display: flex;
  align-items: flex-start;
  justify-content: center;
  background: transparent;
  min-height: 0;
}
#bb_live_message { min-height: 0; width: 100%; max-width: 520px; font-family: inherit; resize: vertical; line-height: 1.4; }
#bb_live_title, #bb_live_footer { width: 100%; max-width: 520px; }
#bb-mitteilung-live-form .bb-live-dt-row { display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-end; max-width: 520px; }
#bb-mitteilung-live-form .bb-live-dt-field { flex: 1 1 200px; min-width: 0; }
#bb-mitteilung-live-form .bb-live-dt-field label { display: block; font-weight: 600; margin-bottom: 4px; }
#bb-mitteilung-live-form .bb-live-dt-field input[type="datetime-local"] { width: 100%; min-width: 0; box-sizing: border-box; }
#bb-mitteilung-live-form .bb-live-template-select-row { display: flex; align-items: center; flex-wrap: wrap; gap: 10px; max-width: 640px; }
#bb-mitteilung-live-form .bb-live-template-select-row select#bb_live_template_id { min-width: 280px; flex: 0 1 auto; }
#bb-mitteilung-live-form select#bb_live_template_id.bb-live-template-select--dirty { border-left: 3px solid #c05621; padding-left: 6px; }
#bb-mitteilung-live-form .bb-live-tpl-save-actions .button { margin-right: 8px; margin-top: 4px; }
.bb-live-page-header { margin: 0 0 12px; }
.bb-live-page-header h1 {
  margin: 0 0 8px;
  line-height: 1.2;
  padding: 0;
}
.bb-live-page-header .bb-live-api-hint {
  margin: 0 0 14px;
  padding-bottom: 14px;
  border-bottom: 1px solid #c3c4c7;
}
.bb-live-page-header .bb-live-header-save { margin: 0 0 0; }
.bb-live-page-header .bb-live-header-save .button.button-primary {
  border-radius: 5px;
  min-height: 32px;
  line-height: 2.15384615;
}
.bb-live-modal { position: fixed; inset: 0; z-index: 100000; display: none; align-items: center; justify-content: center; padding: 24px; box-sizing: border-box; }
.bb-live-modal.bb-live-modal--open { display: flex; }
.bb-live-modal-backdrop { position: absolute; inset: 0; background: rgba(0,0,0,0.45); }
.bb-live-modal-panel {
  position: relative; width: 100%; max-width: 440px; margin: auto;
  background: #fff; border: 1px solid #c3c4c7; border-radius: 5px;
  box-shadow: 0 8px 32px rgba(0,0,0,0.18); padding: 20px 22px;
}
.bb-live-modal-title { margin: 0 0 10px; font-size: 1.1em; line-height: 1.35; color: #1d2327; }
.bb-live-modal-message { margin: 0 0 16px; line-height: 1.55; color: #2c3338; }
.bb-live-modal-input-wrap { margin: 0 0 16px; }
.bb-live-modal-input-wrap label { display: block; font-weight: 600; margin-bottom: 6px; color: #1d2327; }
.bb-live-modal-input-wrap input[type="text"] { width: 100%; max-width: 100%; box-sizing: border-box; }
.bb-live-modal-duplicate-hint { margin: -4px 0 14px; padding: 10px 12px; background: #fcf0f1; border: 1px solid #d63638; border-left-width: 4px; border-radius: 5px; color: #1d2327; font-size: 13px; line-height: 1.45; font-weight: 600; }
.bb-live-modal-actions { margin: 0; display: flex; gap: 8px; justify-content: flex-end; flex-wrap: wrap; }
</style>';
    echo '<div class="bb-live-page-header">';
    echo '<h1>' . esc_html__('Aktuelle Mitteilung', 'buergerbus-mitteilungen') . '</h1>';
    echo '<p class="description bb-live-api-hint">';
    esc_html_e('Öffentliche API:', 'buergerbus-mitteilungen');
    echo ' <code>' . esc_html($rest_url) . '</code></p>';
    echo '<p class="bb-live-header-save"><button type="submit" class="button button-primary" form="bb-mitteilung-live-form">' . esc_html__('Speichern', 'buergerbus-mitteilungen') . '</button></p>';
    echo '</div>';
    if ($saved) {
        echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('Gespeichert.', 'buergerbus-mitteilungen') . '</p></div>';
    }
    if ($errg !== '') {
        echo '<div class="notice notice-error"><p>' . esc_html($errg) . '</p></div>';
    }
    if ($tpl_saved) {
        $msg = $tpl_new
            ? __('Neue Mitteilung wurde gespeichert und ist jetzt ausgewählt.', 'buergerbus-mitteilungen')
            : __('Die Mitteilung wurde in WordPress aktualisiert.', 'buergerbus-mitteilungen');
        echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($msg) . '</p></div>';
    }
    if ($tpl_err !== '') {
        echo '<div class="notice notice-error is-dismissible"><p><strong>' . esc_html__('Mitteilung konnte nicht gespeichert werden.', 'buergerbus-mitteilungen') . '</strong> ' . esc_html($tpl_err) . '</p></div>';
    }

    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" id="bb-mitteilung-live-form">';
    wp_nonce_field('bb_mitteilung_save_live');
    echo '<input type="hidden" name="action" value="bb_mitteilung_save_live" />';
    echo '<input type="hidden" name="bb_live_type" id="bb_live_type" value="' . esc_attr($type) . '" />';
    echo '<input type="checkbox" name="bb_live_no_service" value="1" id="bb_live_no_service" class="screen-reader-text" tabindex="-1" ' . checked($noService, true, false) . ' />';

    echo '<table class="form-table" role="presentation">';
    echo '<tr><th scope="row">' . esc_html__('Aktiv', 'buergerbus-mitteilungen') . '</th><td><label><input type="checkbox" name="bb_live_active" value="1" id="bb_live_active" ' . checked($live, true, false) . '> ';
    esc_html_e('Mitteilung ausspielen', 'buergerbus-mitteilungen');
    echo '</label></td></tr>';

    echo '<tr><th scope="row"><label for="bb_live_template_id">' . esc_html__('Mitteilung', 'buergerbus-mitteilungen') . '</label></th><td>';
    echo '<div class="bb-live-template-select-row">';
    echo '<select name="bb_live_template_id" id="bb_live_template_id">';
    echo '<option value="0">' . esc_html__('— Keine (aktueller Formularstand) —', 'buergerbus-mitteilungen') . '</option>';
    foreach ($template_posts as $p) {
        if (! isset($templates_for_js[ (string) (int) $p->ID ] ) ) {
            continue;
        }
        echo '<option value="' . esc_attr((string) (int) $p->ID) . '" ' . selected($selected_tpl, (int) $p->ID, false) . '>';
        echo esc_html(get_the_title($p));
        echo '</option>';
    }
    echo '</select>';
    echo '<button type="button" class="button button-small" id="bb_live_template_restore" style="display:none;" title="' . esc_attr__('Mitteilung wiederherstellen', 'buergerbus-mitteilungen') . '">' . esc_html__('Mitteilung wiederherstellen', 'buergerbus-mitteilungen') . '</button>';
    echo '</div>';
    echo '<p class="bb-live-tpl-save-actions">';
    echo '<button type="button" class="button" id="bb_live_tpl_update">' . esc_html__('Ausgewählte Mitteilung aktualisieren', 'buergerbus-mitteilungen') . '</button> ';
    echo '<button type="button" class="button" id="bb_live_tpl_new">' . esc_html__('Als neue Mitteilung speichern…', 'buergerbus-mitteilungen') . '</button>';
    echo '</p>';
    echo '<p class="description">' . esc_html__('Aktualisieren ersetzt nur den Inhalt der gewählten Mitteilung. „Neu“ legt eine neue Mitteilung an.', 'buergerbus-mitteilungen') . '</p>';
    echo '</td></tr>';

    echo '<tr><th scope="row">' . esc_html__('Typ & Fahrstatus', 'buergerbus-mitteilungen') . '</th><td>';
    echo '<div class="bb-live-type-picker">';
    $type_labels = array(
        'important'    => __('Wichtig', 'buergerbus-mitteilungen'),
        'notification' => __('Hinweis', 'buergerbus-mitteilungen'),
        'info'         => __('Info', 'buergerbus-mitteilungen'),
    );
    $type_icons  = array('important' => '🚫', 'notification' => '⚠️', 'info' => 'ⓘ');
    foreach ($type_labels as $tkey => $tlabel) {
        $is_on    = ( $type === $tkey );
        $active   = $is_on ? ' active' : '';
        $pressed  = $is_on ? 'true' : 'false';
        $icon     = $type_icons[ $tkey ];
        echo '<button type="button" class="bb-live-type-opt' . esc_attr($active) . '" data-type="' . esc_attr($tkey) . '" aria-pressed="' . esc_attr($pressed) . '">';
        echo '<span class="bb-live-type-ico" aria-hidden="true">' . esc_html($icon) . '</span>';
        echo esc_html($tlabel);
        echo '</button>';
    }
    echo '<span class="bb-live-type-picker-spacer"></span>';
    $ns_class = $noService ? ' bb-live-type-opt active-noservice' : ' bb-live-type-opt';
    echo '<button type="button" class="' . esc_attr(trim($ns_class)) . '" id="bb_live_no_service_toggle" aria-pressed="' . esc_attr($noService ? 'true' : 'false') . '">';
    echo '<span class="bb-live-type-ico" aria-hidden="true">🚌</span>';
    echo '<span class="bb-live-nosvc-off">' . esc_html__('Bus fährt', 'buergerbus-mitteilungen') . '</span>';
    echo '<span class="bb-live-nosvc-on">' . esc_html__('Kein Betrieb', 'buergerbus-mitteilungen') . '</span>';
    echo '</button>';
    echo '</div>';
    echo '</td></tr>';

    echo '<tr><th scope="row"><label for="bb_live_title">' . esc_html__('Titel', 'buergerbus-mitteilungen') . '</label></th><td>';
    echo '<input type="text" name="bb_live_title" id="bb_live_title" class="regular-text" value="' . esc_attr($title) . '" autocomplete="off" /></td></tr>';

    echo '<tr><th scope="row"><label for="bb_live_message">' . esc_html__('Nachricht', 'buergerbus-mitteilungen') . '</label></th><td>';
    echo '<textarea name="bb_live_message" id="bb_live_message" class="large-text" rows="3" cols="50">' . esc_textarea($message) . '</textarea></td></tr>';

    echo '<tr><th scope="row"><label for="bb_live_footer">' . esc_html__('Fußzeile (optional)', 'buergerbus-mitteilungen') . '</label></th><td>';
    echo '<input type="text" name="bb_live_footer" id="bb_live_footer" class="regular-text" value="' . esc_attr($footer) . '" autocomplete="off" /></td></tr>';

    echo '<tr><th scope="row">' . esc_html__('Gültigkeit', 'buergerbus-mitteilungen') . '</th><td>';
    echo '<div class="bb-live-dt-row">';
    echo '<div class="bb-live-dt-field"><label for="bb_live_starts">' . esc_html__('Gültig ab (optional)', 'buergerbus-mitteilungen') . '</label>';
    echo '<input type="datetime-local" name="bb_live_starts" id="bb_live_starts" value="' . esc_attr(bb_mitteilung_datetime_local_value($starts)) . '"></div>';
    echo '<div class="bb-live-dt-field"><label for="bb_live_until">' . esc_html__('Gültig bis (optional)', 'buergerbus-mitteilungen') . '</label>';
    echo '<input type="datetime-local" name="bb_live_until" id="bb_live_until" value="' . esc_attr(bb_mitteilung_datetime_local_value($until)) . '"></div>';
    echo '</div>';
    echo '<p class="description">' . esc_html__('Leer bei „Gültig ab“ = sofort; leer bei „Gültig bis“ = unbegrenzt.', 'buergerbus-mitteilungen') . '</p></td></tr>';

    echo '<tr><th scope="row">' . esc_html__('Darstellung', 'buergerbus-mitteilungen') . '</th><td>';
    echo '<div class="bb-live-preview-section"><details open><summary>' . esc_html__('Vorschau', 'buergerbus-mitteilungen') . '</summary>';
    echo '<div class="bb-live-preview-frame" id="bb-live-preview-frame"></div></details></div></td></tr>';

    echo '</table>';
    echo '</form>';

    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" id="bb-tpl-from-live-form" class="hidden" style="display:none;" aria-hidden="true">';
    wp_nonce_field('bb_mitteilung_template_from_live');
    echo '<input type="hidden" name="action" value="bb_mitteilung_template_from_live" />';
    echo '<input type="hidden" name="bb_tpl_cmd" id="bb_tpl_cmd_field" value="" />';
    echo '<input type="hidden" name="bb_new_template_label" id="bb_new_template_label_field" value="" />';
    echo '<input type="hidden" name="bb_live_template_id" id="bb_tpl_sync_template_id" value="" />';
    echo '<input type="hidden" name="bb_live_type" id="bb_tpl_sync_type" value="" />';
    echo '<input type="hidden" name="bb_live_title" id="bb_tpl_sync_title" value="" />';
    echo '<input type="hidden" name="bb_live_message" id="bb_tpl_sync_message" value="" />';
    echo '<input type="hidden" name="bb_live_footer" id="bb_tpl_sync_footer" value="" />';
    echo '<input type="hidden" value="1" id="bb_tpl_sync_no_service" />';
    echo '</form>';

    echo '<div id="bb-live-modal" class="bb-live-modal" hidden role="dialog" aria-modal="true" aria-labelledby="bb-live-modal-title">';
    echo '<div class="bb-live-modal-backdrop" id="bb-live-modal-backdrop" aria-hidden="true"></div>';
    echo '<div class="bb-live-modal-panel">';
    echo '<h2 id="bb-live-modal-title" class="bb-live-modal-title"></h2>';
    echo '<p id="bb-live-modal-message" class="bb-live-modal-message"></p>';
    echo '<div id="bb-live-modal-input-wrap" class="bb-live-modal-input-wrap" style="display:none;">';
    echo '<label for="bb-live-modal-input"><span id="bb-live-modal-input-label"></span></label>';
    echo '<input type="text" id="bb-live-modal-input" class="large-text" autocomplete="off" />';
    echo '</div>';
    echo '<p id="bb-live-modal-duplicate-hint" class="bb-live-modal-duplicate-hint" style="display:none;" role="alert"></p>';
    echo '<p class="bb-live-modal-actions">';
    echo '<button type="button" class="button" id="bb-live-modal-cancel">' . esc_html__('Abbrechen', 'buergerbus-mitteilungen') . '</button>';
    echo '<button type="button" class="button button-primary" id="bb-live-modal-confirm">' . esc_html__('OK', 'buergerbus-mitteilungen') . '</button>';
    echo '</p></div></div>';

    $json = wp_json_encode(
        $templates_for_js,
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
    );
    if (! is_string($json)) {
        $json = '{}';
    }
    $verstanden_json = wp_json_encode(
        __('Verstanden', 'buergerbus-mitteilungen'),
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
    );
    if (! is_string($verstanden_json)) {
        $verstanden_json = '"OK"';
    }
    $tpl_ui_json = wp_json_encode(
        array(
            'confirmUpdate' => __( 'Die ausgewählte Mitteilung in WordPress mit dem aktuellen Formularinhalt überschreiben?', 'buergerbus-mitteilungen' ),
            'promptNew'     => __( 'Name der neuen Mitteilung (Label in der Liste):', 'buergerbus-mitteilungen' ),
            'needTemplate'  => __( 'Zum Aktualisieren bitte eine Mitteilung im Dropdown auswählen oder „Als neue Mitteilung speichern“ verwenden.', 'buergerbus-mitteilungen' ),
            'emptyMessage'  => __( 'Nachricht darf nicht leer sein.', 'buergerbus-mitteilungen' ),
            'titleHint'     => __( 'Hinweis', 'buergerbus-mitteilungen' ),
            'titleConfirm'  => __( 'Mitteilung überschreiben?', 'buergerbus-mitteilungen' ),
            'titleNew'      => __( 'Neue Mitteilung', 'buergerbus-mitteilungen' ),
            'btnCancel'     => __( 'Abbrechen', 'buergerbus-mitteilungen' ),
            'btnOverwrite'  => __( 'Überschreiben', 'buergerbus-mitteilungen' ),
            'btnCreate'     => __( 'Anlegen', 'buergerbus-mitteilungen' ),
            'btnOk'         => __( 'OK', 'buergerbus-mitteilungen' ),
            'duplicateHint' => __( 'Mitteilung existiert bereits', 'buergerbus-mitteilungen' ),
        ),
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
    );
    if (! is_string($tpl_ui_json)) {
        $tpl_ui_json = '{}';
    }

    echo '<script>
(function () {
    var T = ' . $json . ';
    var MANUAL = ' . $manual_snapshot . ';
    var VERSTANDEN = ' . $verstanden_json . ';
    var TPL_UI = ' . $tpl_ui_json . ';
    var sel = document.getElementById("bb_live_template_id");
    var modalEscapeHandler = null;
    var modalPromptDupSync = null;

    function collectExistingTemplateLabels() {
        tplOptEnsureOriginalStored();
        var labels = [];
        if (!sel) { return labels; }
        var i;
        for (i = 0; i < sel.options.length; i++) {
            var o = sel.options[i];
            if (o.value === "0") { continue; }
            var t = o.getAttribute("data-bb-original-label");
            if (t == null || t === "") {
                t = tplOptStripStar(o.text);
            }
            t = String(t).trim();
            if (t !== "") { labels.push(t); }
        }
        return labels;
    }

    function isTplLabelTakenByExisting(name) {
        name = String(name || "").trim();
        if (!name) { return false; }
        var nLow = name.toLowerCase();
        var list = collectExistingTemplateLabels();
        var i;
        for (i = 0; i < list.length; i++) {
            if (String(list[i]).toLowerCase() === nLow) { return true; }
        }
        return false;
    }

    function openLiveModal(opts) {
        var root = document.getElementById("bb-live-modal");
        var titleEl = document.getElementById("bb-live-modal-title");
        var msgEl = document.getElementById("bb-live-modal-message");
        var wrapIn = document.getElementById("bb-live-modal-input-wrap");
        var labIn = document.getElementById("bb-live-modal-input-label");
        var inputIn = document.getElementById("bb-live-modal-input");
        var btnC = document.getElementById("bb-live-modal-cancel");
        var btnO = document.getElementById("bb-live-modal-confirm");
        var dupHintElPre = document.getElementById("bb-live-modal-duplicate-hint");
        if (!root || !titleEl || !msgEl || !btnC || !btnO) { return; }
        if (modalPromptDupSync && inputIn) {
            inputIn.removeEventListener("input", modalPromptDupSync);
            modalPromptDupSync = null;
        }
        if (dupHintElPre) { dupHintElPre.style.display = "none"; dupHintElPre.textContent = ""; }
        btnO.disabled = false;
        titleEl.textContent = opts.title || "";
        var msgText = opts.message || "";
        msgEl.textContent = msgText;
        msgEl.style.display = msgText ? "" : "none";
        if (opts.mode === "prompt" && wrapIn && inputIn && labIn) {
            wrapIn.style.display = "";
            labIn.textContent = opts.inputLabel || "";
            inputIn.value = opts.inputDefault != null ? opts.inputDefault : "";
        } else if (wrapIn) {
            wrapIn.style.display = "none";
        }
        if (opts.mode === "alert") {
            btnC.style.display = "none";
            btnO.textContent = opts.confirmText || TPL_UI.btnOk;
        } else {
            btnC.style.display = "";
            btnC.textContent = opts.cancelText || TPL_UI.btnCancel;
            btnO.textContent = opts.confirmText || TPL_UI.btnOk;
        }
        root.removeAttribute("hidden");
        root.classList.add("bb-live-modal--open");
        root.setAttribute("aria-hidden", "false");

        function onConfirm() {
            var v;
            if (opts.mode === "prompt") {
                v = inputIn ? String(inputIn.value).trim() : "";
                if (!v) { return; }
                if (isTplLabelTakenByExisting(v)) { return; }
            } else {
                v = true;
            }
            closeLiveModal();
            if (typeof opts.onConfirm === "function") { opts.onConfirm(v); }
        }
        function onCancel() {
            closeLiveModal();
            if (typeof opts.onCancel === "function") { opts.onCancel(); }
        }

        var nc = btnC.cloneNode(true);
        btnC.parentNode.replaceChild(nc, btnC);
        var no = btnO.cloneNode(true);
        btnO.parentNode.replaceChild(no, btnO);
        nc.addEventListener("click", onCancel);
        no.addEventListener("click", onConfirm);

        var dupHintEl = document.getElementById("bb-live-modal-duplicate-hint");
        function syncPromptDupForOpen() {
            if (opts.mode !== "prompt" || !inputIn || !dupHintEl) { return; }
            var raw = String(inputIn.value).trim();
            var taken = raw !== "" && isTplLabelTakenByExisting(raw);
            if (taken) {
                dupHintEl.textContent = TPL_UI.duplicateHint || "";
                dupHintEl.style.display = "";
            } else {
                dupHintEl.style.display = "none";
                dupHintEl.textContent = "";
            }
            no.disabled = taken || raw === "";
        }
        if (opts.mode === "prompt" && inputIn) {
            modalPromptDupSync = function () { syncPromptDupForOpen(); };
            inputIn.addEventListener("input", modalPromptDupSync);
            syncPromptDupForOpen();
        } else {
            if (dupHintEl) { dupHintEl.style.display = "none"; dupHintEl.textContent = ""; }
            if (no) { no.disabled = false; }
        }

        var bd = document.getElementById("bb-live-modal-backdrop");
        if (bd) {
            bd.onclick = function () {
                if (opts.mode === "alert") { onConfirm(); }
                else { onCancel(); }
            };
        }
        if (modalEscapeHandler) {
            document.removeEventListener("keydown", modalEscapeHandler);
        }
        modalEscapeHandler = function (e) {
            if (e.key === "Escape") {
                if (opts.mode === "alert") { onConfirm(); }
                else { onCancel(); }
            }
        };
        document.addEventListener("keydown", modalEscapeHandler);
        window.setTimeout(function () {
            var cEl = document.getElementById("bb-live-modal-confirm");
            if (opts.mode === "prompt" && inputIn) {
                inputIn.onkeydown = function (ke) {
                    if (ke.key === "Enter") {
                        ke.preventDefault();
                        if (cEl && !cEl.disabled) { cEl.click(); }
                    }
                };
                inputIn.focus();
                inputIn.select();
            } else if (cEl) {
                cEl.focus();
            }
        }, 10);
    }

    function closeLiveModal() {
        var inputInClose = document.getElementById("bb-live-modal-input");
        if (modalPromptDupSync && inputInClose) {
            inputInClose.removeEventListener("input", modalPromptDupSync);
            modalPromptDupSync = null;
        }
        if (inputInClose) { inputInClose.onkeydown = null; }
        var dupH = document.getElementById("bb-live-modal-duplicate-hint");
        if (dupH) { dupH.style.display = "none"; dupH.textContent = ""; }
        var cFix = document.getElementById("bb-live-modal-confirm");
        if (cFix) { cFix.disabled = false; }
        var root = document.getElementById("bb-live-modal");
        if (root) {
            root.classList.remove("bb-live-modal--open");
            root.setAttribute("hidden", "hidden");
            root.setAttribute("aria-hidden", "true");
        }
        if (modalEscapeHandler) {
            document.removeEventListener("keydown", modalEscapeHandler);
            modalEscapeHandler = null;
        }
    }

    function currentTplPayload() {
        return {
            type: (hid("bb_live_type") && hid("bb_live_type").value) || "important",
            title: (hid("bb_live_title") && hid("bb_live_title").value) || "",
            message: (hid("bb_live_message") && hid("bb_live_message").value) || "",
            footer: (hid("bb_live_footer") && hid("bb_live_footer").value) || "",
            noService: !!(hid("bb_live_no_service") && hid("bb_live_no_service").checked)
        };
    }

    function normTplStr(s) {
        return String(s || "").replace(/\r\n/g, "\n").trim();
    }

    function isSameAsTemplate(d) {
        if (!d) { return true; }
        var c = currentTplPayload();
        if ((d.type || "important") !== c.type) { return false; }
        if (normTplStr(d.title) !== normTplStr(c.title)) { return false; }
        if (normTplStr(d.message) !== normTplStr(c.message)) { return false; }
        if (normTplStr(d.footer) !== normTplStr(c.footer)) { return false; }
        if (!!d.noService !== !!c.noService) { return false; }
        return true;
    }

    function tplOptStripStar(text) {
        return String(text || "").replace(/\s*\*$/g, "").trim();
    }

    function tplOptEnsureOriginalStored() {
        if (!sel) { return; }
        var i;
        for (i = 0; i < sel.options.length; i++) {
            var o = sel.options[i];
            if (o.value === "0") { continue; }
            if (!o.getAttribute("data-bb-original-label")) {
                o.setAttribute("data-bb-original-label", tplOptStripStar(o.text));
            }
        }
    }

    function tplOptResetAllLabels() {
        if (!sel) { return; }
        var i;
        for (i = 0; i < sel.options.length; i++) {
            var o = sel.options[i];
            var orig = o.getAttribute("data-bb-original-label");
            if (orig != null && orig !== "") {
                o.text = orig;
            }
        }
    }

    function updateTemplateDirtyUi() {
        if (!sel) {
            return;
        }
        var btnR = hid("bb_live_template_restore");
        var id = sel.value;
        tplOptEnsureOriginalStored();
        tplOptResetAllLabels();
        if (btnR) { btnR.style.display = "none"; }
        sel.classList.remove("bb-live-template-select--dirty");
        if (id === "0") {
            return;
        }
        var d = T[id];
        if (!d) {
            return;
        }
        var dirty = !isSameAsTemplate(d);
        if (dirty) {
            var opt = sel.options[sel.selectedIndex];
            var orig = opt ? opt.getAttribute("data-bb-original-label") : null;
            if (opt && orig != null) {
                opt.text = orig + "*";
            }
            if (btnR) { btnR.style.display = "inline-block"; }
            sel.classList.add("bb-live-template-select--dirty");
        }
    }

    function hid(id) { return document.getElementById(id); }
    function setVal(el, v) { if (el) { el.value = v; } }

    function escapeHtml(text) {
        var div = document.createElement("div");
        div.textContent = text == null ? "" : String(text);
        return div.innerHTML;
    }

    function displayTitle(typ, ti) {
        var t = (ti || "").trim();
        if (t) { return t; }
        if (typ === "notification") { return "Hinweis"; }
        if (typ === "info") { return "Information"; }
        return "Wichtig";
    }

    function updatePreview() {
        var typ = (hid("bb_live_type") && hid("bb_live_type").value) || "important";
        var ti = (hid("bb_live_title") && hid("bb_live_title").value) || "";
        var msg = (hid("bb_live_message") && hid("bb_live_message").value) || "";
        var ft = (hid("bb_live_footer") && hid("bb_live_footer").value) || "";
        var title = displayTitle(typ, ti);
        var message = msg.trim() ? msg : "(Nachricht eingeben…)";
        var icon = typ === "notification" ? "⚠️" : typ === "info"
            ? "<span style=\\"font-family: Georgia, serif; font-style: italic; font-weight: 700; color: #fff;\\">i</span>"
            : "🚫";
        var headerColors = {
            important: "linear-gradient(135deg, #dc2626 0%, #b91c1c 100%)",
            notification: "linear-gradient(135deg, #f59e0b 0%, #d97706 100%)",
            info: "linear-gradient(135deg, #0ea5e9 0%, #0284c7 100%)"
        };
        var grad = headerColors[typ] || headerColors.important;
        var footerHtml = ft.trim()
            ? "<div style=\\"padding: 12px 16px; background: rgba(255,255,255,0.05); border-top: 1px solid rgba(255,255,255,0.1);\\"><p style=\\"font-size: 0.8rem; color: #aaa; margin: 0; text-align: center;\\">" + escapeHtml(ft) + "</p></div>"
            : "";
        var frame = hid("bb-live-preview-frame");
        if (frame) {
            frame.innerHTML =
                "<div style=\\"background: #1e1e2e; border-radius: 16px; max-width: 320px; width: 100%; overflow: hidden; box-shadow: 0 16px 48px rgba(0,0,0,0.5);\\">" +
                "<div style=\\"padding: 16px 16px 12px; text-align: center; background: " + grad + ";\\">" +
                "<span style=\\"font-size: 2rem; display: block; width: 2.5rem; height: 2.5rem; line-height: 2.5rem; margin: 0 auto 6px; text-align: center;\\">" + icon + "</span>" +
                "<h2 style=\\"font-size: 1.1rem; font-weight: 700; color: #fff; margin: 0;\\">" + escapeHtml(title) + "</h2></div>" +
                "<div style=\\"padding: 16px; text-align: center;\\"><p style=\\"font-size: 0.9rem; line-height: 1.5; color: #e0e0e0; margin: 0; white-space: pre-wrap;\\">" + escapeHtml(message) + "</p></div>" +
                footerHtml +
                "<div style=\\"padding: 12px; background: rgba(255,255,255,0.1); text-align: center; color: #fff; font-weight: 600; font-size: 0.85rem;\\">" + escapeHtml(VERSTANDEN) + "</div></div>";
        }
        updateTemplateDirtyUi();
    }

    function selectType(typ) {
        var h = hid("bb_live_type");
        if (h) { h.value = typ; }
        document.querySelectorAll(".bb-live-type-opt[data-type]").forEach(function (btn) {
            var on = btn.getAttribute("data-type") === typ;
            btn.classList.toggle("active", on);
            btn.setAttribute("aria-pressed", on ? "true" : "false");
        });
        updatePreview();
    }

    function syncNoSvcUi() {
        var cb = hid("bb_live_no_service");
        var btn = hid("bb_live_no_service_toggle");
        if (!cb || !btn) { return; }
        btn.classList.toggle("active-noservice", cb.checked);
        btn.setAttribute("aria-pressed", cb.checked ? "true" : "false");
    }

    function toggleNoService() {
        var cb = hid("bb_live_no_service");
        if (!cb) { return; }
        cb.checked = !cb.checked;
        syncNoSvcUi();
        updateTemplateDirtyUi();
    }

    function applyTpl() {
        if (!sel) {
            return;
        }
        var id = sel.value;
        var d = T[id];
        if (!d) { return; }
        setVal(hid("bb_live_title"), d.title || "");
        setVal(hid("bb_live_message"), d.message || "");
        setVal(hid("bb_live_footer"), d.footer || "");
        var cb = hid("bb_live_no_service");
        if (cb) { cb.checked = !!d.noService; }
        syncNoSvcUi();
        selectType(d.type || "important");
    }

    function restoreManual() {
        if (!MANUAL) { return; }
        setVal(hid("bb_live_title"), MANUAL.title || "");
        setVal(hid("bb_live_message"), MANUAL.message || "");
        setVal(hid("bb_live_footer"), MANUAL.footer || "");
        var cb = hid("bb_live_no_service");
        if (cb) { cb.checked = !!MANUAL.noService; }
        syncNoSvcUi();
        selectType(MANUAL.type || "important");
    }

    function bindInputs() {
        ["bb_live_title", "bb_live_message", "bb_live_footer"].forEach(function (id) {
            var el = hid(id);
            if (!el) { return; }
            el.addEventListener("input", updatePreview);
            el.addEventListener("change", updatePreview);
        });
    }

    document.querySelectorAll(".bb-live-type-opt[data-type]").forEach(function (btn) {
        btn.addEventListener("click", function () {
            selectType(btn.getAttribute("data-type"));
        });
    });
    var nsBtn = hid("bb_live_no_service_toggle");
    if (nsBtn) { nsBtn.addEventListener("click", toggleNoService); }

    function syncTplFormFromLive(cmd, newLabel) {
        var f = hid("bb-tpl-from-live-form");
        if (!f || !sel) {
            return;
        }
        setVal(hid("bb_tpl_cmd_field"), cmd);
        setVal(hid("bb_new_template_label_field"), newLabel || "");
        setVal(hid("bb_tpl_sync_template_id"), sel.value);
        setVal(hid("bb_tpl_sync_type"), (hid("bb_live_type") && hid("bb_live_type").value) || "important");
        setVal(hid("bb_tpl_sync_title"), (hid("bb_live_title") && hid("bb_live_title").value) || "");
        setVal(hid("bb_tpl_sync_message"), (hid("bb_live_message") && hid("bb_live_message").value) || "");
        setVal(hid("bb_tpl_sync_footer"), (hid("bb_live_footer") && hid("bb_live_footer").value) || "");
        var nsMir = hid("bb_tpl_sync_no_service");
        var ns = hid("bb_live_no_service");
        if (nsMir && ns) {
            if (ns.checked) {
                nsMir.name = "bb_live_no_service";
                nsMir.value = "1";
            } else {
                nsMir.removeAttribute("name");
            }
        }
    }

    function updateTplSaveButtons() {
        var upd = hid("bb_live_tpl_update");
        if (upd && sel) {
            upd.disabled = sel.value === "0";
        }
    }

    if (sel) {
        sel.addEventListener("change", function () {
            if (sel.value === "0") { restoreManual(); }
            else { applyTpl(); }
            updateTplSaveButtons();
        });
    }

    var restoreTplBtn = hid("bb_live_template_restore");
    if (restoreTplBtn) {
        restoreTplBtn.addEventListener("click", function () {
            if (!sel || sel.value === "0") { return; }
            applyTpl();
        });
    }

    var btnTplUpd = hid("bb_live_tpl_update");
    if (btnTplUpd) {
        btnTplUpd.addEventListener("click", function () {
            if (!sel || sel.value === "0") {
                openLiveModal({
                    mode: "alert",
                    title: TPL_UI.titleHint,
                    message: TPL_UI.needTemplate,
                    confirmText: TPL_UI.btnOk
                });
                return;
            }
            var msg = (hid("bb_live_message") && hid("bb_live_message").value) || "";
            if (!String(msg).trim()) {
                openLiveModal({
                    mode: "alert",
                    title: TPL_UI.titleHint,
                    message: TPL_UI.emptyMessage,
                    confirmText: TPL_UI.btnOk
                });
                return;
            }
            openLiveModal({
                mode: "confirm",
                title: TPL_UI.titleConfirm,
                message: TPL_UI.confirmUpdate,
                cancelText: TPL_UI.btnCancel,
                confirmText: TPL_UI.btnOverwrite,
                onConfirm: function () {
                    syncTplFormFromLive("update", "");
                    var tf = hid("bb-tpl-from-live-form");
                    if (tf) { tf.submit(); }
                }
            });
        });
    }
    var btnTplNew = hid("bb_live_tpl_new");
    if (btnTplNew) {
        btnTplNew.addEventListener("click", function () {
            var msg = (hid("bb_live_message") && hid("bb_live_message").value) || "";
            if (!String(msg).trim()) {
                openLiveModal({
                    mode: "alert",
                    title: TPL_UI.titleHint,
                    message: TPL_UI.emptyMessage,
                    confirmText: TPL_UI.btnOk
                });
                return;
            }
            var nameDefault = "";
            if (sel && sel.value !== "0") {
                var opt = sel.options[sel.selectedIndex];
                if (opt) {
                    nameDefault = String(opt.text || "").trim();
                }
            }
            openLiveModal({
                mode: "prompt",
                title: TPL_UI.titleNew,
                message: "",
                inputLabel: TPL_UI.promptNew,
                inputDefault: nameDefault,
                cancelText: TPL_UI.btnCancel,
                confirmText: TPL_UI.btnCreate,
                onConfirm: function (name) {
                    name = String(name || "").trim();
                    if (!name) { return; }
                    syncTplFormFromLive("create", name);
                    var tf = hid("bb-tpl-from-live-form");
                    if (tf) { tf.submit(); }
                }
            });
        });
    }

    bindInputs();

    function runInit() {
        syncNoSvcUi();
        var typ = (hid("bb_live_type") && hid("bb_live_type").value) || "important";
        selectType(typ);
        updateTemplateDirtyUi();
        updateTplSaveButtons();
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", runInit);
    } else {
        runInit();
    }
})();
</scr' . 'ipt>';

    echo '</div>';
}

/**
 * Normalize stored ISO-ish string to datetime-local input value.
 */
function bb_mitteilung_datetime_local_value(string $stored): string {
    $stored = trim($stored);
    if ($stored === '') {
        return '';
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}/', $stored)) {
        return substr($stored, 0, 16);
    }
    $ts = strtotime($stored);
    if ($ts === false) {
        return '';
    }

    return wp_date('Y-m-d\TH:i', $ts);
}

/**
 * Live-form POST → template field payload (Nachricht Pflicht).
 *
 * @return array{type: string, title: string, message: string, footer: string, no_service: bool}|null
 */
function bb_mitteilung_live_template_payload_from_post(): ?array {
    $message = isset($_POST['bb_live_message']) ? sanitize_textarea_field(wp_unslash($_POST['bb_live_message'])) : '';
    if ($message === '') {
        return null;
    }

    return array(
        'type'       => bb_mitteilung_sanitize_typ($_POST['bb_live_type'] ?? 'important'),
        'title'      => isset($_POST['bb_live_title']) ? sanitize_text_field(wp_unslash($_POST['bb_live_title'])) : '',
        'message'    => $message,
        'footer'     => isset($_POST['bb_live_footer']) ? sanitize_text_field(wp_unslash($_POST['bb_live_footer'])) : '',
        'no_service' => ! empty($_POST['bb_live_no_service']),
    );
}

/**
 * Schreibt Typ/Titel/Nachricht/Fußzeile/kein Betrieb auf einen bb_mitteilung-Beitrag.
 *
 * @param array{type:string,title:string,message:string,footer:string,no_service:bool} $p
 * @return \WP_Error|null WP_Error bei wp_update_post-Fehler.
 */
function bb_mitteilung_apply_payload_to_template_post(int $post_id, array $p) {
    $updated = wp_update_post(
        array(
            'ID'           => $post_id,
            'post_content' => wp_slash($p['message']),
        ),
        true
    );
    if (is_wp_error($updated)) {
        return $updated;
    }

    update_post_meta($post_id, BB_MITTEILUNG_PREFIX . 'typ', $p['type']);
    update_post_meta($post_id, BB_MITTEILUNG_PREFIX . 'titel', $p['title']);
    update_post_meta($post_id, BB_MITTEILUNG_PREFIX . 'fusszeile', $p['footer']);
    if ($p['no_service']) {
        update_post_meta($post_id, BB_MITTEILUNG_PREFIX . 'kein_betrieb', true);
    } else {
        delete_post_meta($post_id, BB_MITTEILUNG_PREFIX . 'kein_betrieb');
    }

    return null;
}

/**
 * @param array{type:string,title:string,message:string,footer:string,no_service:bool} $p
 */
function bb_mitteilung_redirect_tpl_live_error(string $message): void {
    wp_safe_redirect(
        add_query_arg(
            array(
                'post_type'     => BB_MITTEILUNG_CPT,
                'page'          => 'bb-mitteilung-live',
                'bb_tpl_error'  => rawurlencode($message),
            ),
            admin_url('edit.php')
        )
    );
    exit;
}

/**
 * Prüft, ob schon eine veröffentlichte Mitteilung mit diesem Listen-Namen (post_title) existiert.
 *
 * @param int $exclude_post_id Von der Prüfung ausnehmen (z. B. bei Erweiterungen), sonst 0.
 */
function bb_mitteilung_template_label_exists(string $label, int $exclude_post_id = 0): bool {
    $label = trim($label);
    if ($label === '') {
        return false;
    }

    global $wpdb;
    if ($exclude_post_id > 0) {
        $found = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish' AND post_title = %s AND ID != %d LIMIT 1",
                BB_MITTEILUNG_CPT,
                $label,
                $exclude_post_id
            )
        );
    } else {
        $found = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish' AND post_title = %s LIMIT 1",
                BB_MITTEILUNG_CPT,
                $label
            )
        );
    }

    return (int) $found > 0;
}

add_action('admin_post_bb_mitteilung_template_from_live', 'bb_mitteilung_handle_template_from_live');
function bb_mitteilung_handle_template_from_live(): void {
    if (! current_user_can('edit_posts')) {
        wp_die(esc_html__('Sie haben keine Berechtigung.', 'buergerbus-mitteilungen'));
    }
    check_admin_referer('bb_mitteilung_template_from_live');

    $cmd    = isset($_POST['bb_tpl_cmd']) ? sanitize_key(wp_unslash($_POST['bb_tpl_cmd'])) : '';
    $payload = bb_mitteilung_live_template_payload_from_post();
    if ($payload === null) {
        bb_mitteilung_redirect_tpl_live_error(__('Nachricht darf nicht leer sein.', 'buergerbus-mitteilungen'));
    }

    $redirect_ok = array(
        'post_type'    => BB_MITTEILUNG_CPT,
        'page'         => 'bb-mitteilung-live',
        'bb_tpl_saved' => '1',
    );

    if ($cmd === 'update') {
        $tpl_id = isset($_POST['bb_live_template_id']) ? (int) $_POST['bb_live_template_id'] : 0;
        if ($tpl_id <= 0) {
            bb_mitteilung_redirect_tpl_live_error(__('Zum Aktualisieren bitte eine Mitteilung wählen.', 'buergerbus-mitteilungen'));
        }
        $tpl_post = get_post($tpl_id);
        if (! $tpl_post || $tpl_post->post_type !== BB_MITTEILUNG_CPT || $tpl_post->post_status !== 'publish') {
            bb_mitteilung_redirect_tpl_live_error(__('Die Mitteilung existiert nicht (mehr).', 'buergerbus-mitteilungen'));
        }
        if (! current_user_can('edit_post', $tpl_id)) {
            wp_die(esc_html__('Sie dürfen diese Mitteilung nicht bearbeiten.', 'buergerbus-mitteilungen'));
        }

        $err = bb_mitteilung_apply_payload_to_template_post($tpl_id, $payload);
        if (is_wp_error($err)) {
            bb_mitteilung_redirect_tpl_live_error($err->get_error_message());
        }

        update_option(BB_FAHRPLAN_LIVE_TEMPLATE_OPTION, $tpl_id, false);

        wp_safe_redirect(add_query_arg($redirect_ok, admin_url('edit.php')));
        exit;
    }

    if ($cmd === 'create') {
        $label = isset($_POST['bb_new_template_label']) ? sanitize_text_field(wp_unslash($_POST['bb_new_template_label'])) : '';
        if ($label === '') {
            bb_mitteilung_redirect_tpl_live_error(__('Bitte einen Namen für die neue Mitteilung angeben.', 'buergerbus-mitteilungen'));
        }

        if (bb_mitteilung_template_label_exists($label)) {
            bb_mitteilung_redirect_tpl_live_error(
                __('Dieser Name ist bereits vergeben: Unter „Alle Mitteilungen“ gibt es schon eine Mitteilung mit demselben Titel (unabhängig von Groß-/Kleinschreibung). Bitte wählen Sie einen anderen Namen.', 'buergerbus-mitteilungen')
            );
        }

        $new_id = wp_insert_post(
            array(
                'post_type'    => BB_MITTEILUNG_CPT,
                'post_status'  => 'publish',
                'post_title'   => $label,
                'post_content' => wp_slash($payload['message']),
            ),
            true
        );

        if (is_wp_error($new_id)) {
            bb_mitteilung_redirect_tpl_live_error($new_id->get_error_message());
        }

        $err = bb_mitteilung_apply_payload_to_template_post((int) $new_id, $payload);
        if (is_wp_error($err)) {
            wp_delete_post((int) $new_id, true);
            bb_mitteilung_redirect_tpl_live_error($err->get_error_message());
        }

        update_option(BB_FAHRPLAN_LIVE_TEMPLATE_OPTION, (int) $new_id, false);
        $redirect_ok['bb_tpl_new'] = '1';

        $alerts_data = bb_mitteilung_get_fahrplan_alerts_data();
        if (isset($alerts_data['alerts'][0]) && is_array($alerts_data['alerts'][0])) {
            $alerts_data['alerts'][0]['id'] = 'wp-vorlage-' . (int) $new_id;
            bb_mitteilung_save_fahrplan_alerts_data($alerts_data);
        }

        wp_safe_redirect(add_query_arg($redirect_ok, admin_url('edit.php')));
        exit;
    }

    bb_mitteilung_redirect_tpl_live_error(__('Unbekannte Aktion.', 'buergerbus-mitteilungen'));
}

add_action('admin_post_bb_mitteilung_save_live', 'bb_mitteilung_handle_save_live');
function bb_mitteilung_handle_save_live(): void {
    if (! current_user_can('edit_posts')) {
        wp_die(esc_html__('Sie haben keine Berechtigung.', 'buergerbus-mitteilungen'));
    }
    check_admin_referer('bb_mitteilung_save_live');

    $tpl_id = isset($_POST['bb_live_template_id']) ? (int) $_POST['bb_live_template_id'] : 0;
    update_option(BB_FAHRPLAN_LIVE_TEMPLATE_OPTION, $tpl_id, false);

    if (empty($_POST['bb_live_active'])) {
        bb_mitteilung_save_fahrplan_alerts_data(array('alerts' => array()));
    } else {
        if ($tpl_id > 0) {
            $tpl_post = get_post($tpl_id);
            if (
                ! $tpl_post
                || $tpl_post->post_type !== BB_MITTEILUNG_CPT
                || $tpl_post->post_status !== 'publish'
            ) {
                wp_safe_redirect(
                    add_query_arg(
                        array(
                            'post_type'     => BB_MITTEILUNG_CPT,
                            'page'          => 'bb-mitteilung-live',
                            'bb_live_error' => rawurlencode(
                                __('Die gewählte Mitteilung existiert nicht (mehr).', 'buergerbus-mitteilungen')
                            ),
                        ),
                        admin_url('edit.php')
                    )
                );
                exit;
            }
        }

        $message = isset($_POST['bb_live_message']) ? sanitize_textarea_field(wp_unslash($_POST['bb_live_message'])) : '';
        if ($message === '') {
            wp_safe_redirect(
                add_query_arg(
                    array(
                        'post_type'     => BB_MITTEILUNG_CPT,
                        'page'          => 'bb-mitteilung-live',
                        'bb_live_error' => rawurlencode(
                            __('Nachricht darf nicht leer sein.', 'buergerbus-mitteilungen')
                        ),
                    ),
                    admin_url('edit.php')
                )
            );
            exit;
        }

        $starts = isset($_POST['bb_live_starts']) ? sanitize_text_field(wp_unslash($_POST['bb_live_starts'])) : '';
        $until  = isset($_POST['bb_live_until']) ? sanitize_text_field(wp_unslash($_POST['bb_live_until'])) : '';

        if ($tpl_id > 0) {
            $alert_id = 'wp-vorlage-' . $tpl_id;
        } else {
            $prev_data = bb_mitteilung_get_fahrplan_alerts_data();
            $prev_id   = isset($prev_data['alerts'][0]['id']) ? (string) $prev_data['alerts'][0]['id'] : '';
            if ($prev_id !== '' && strpos($prev_id, 'wp-live-') === 0) {
                $alert_id = $prev_id;
            } else {
                $alert_id = 'wp-live-' . gmdate('Y-m-d');
            }
        }

        $alert = array(
            'id'      => $alert_id,
            'type'    => bb_mitteilung_sanitize_typ($_POST['bb_live_type'] ?? 'important'),
            'title'   => isset($_POST['bb_live_title']) ? sanitize_text_field(wp_unslash($_POST['bb_live_title'])) : '',
            'message' => $message,
            'footer'  => isset($_POST['bb_live_footer']) ? sanitize_textarea_field(wp_unslash($_POST['bb_live_footer'])) : '',
            'starts'  => $starts,
            'until'   => $until,
        );
        if (! empty($_POST['bb_live_no_service'])) {
            $alert['noService'] = true;
        }
        bb_mitteilung_save_fahrplan_alerts_data(
            array('alerts' => array( bb_mitteilung_sanitize_fahrplan_alert_item($alert) ))
        );
    }

    wp_safe_redirect(
        add_query_arg(
            array(
                'post_type'      => BB_MITTEILUNG_CPT,
                'page'           => 'bb-mitteilung-live',
                'bb_live_saved' => '1',
            ),
            admin_url('edit.php')
        )
    );
    exit;
}
