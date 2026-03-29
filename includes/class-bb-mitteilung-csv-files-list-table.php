<?php
/**
 * WP_List_Table für CSV-Dateien im Import-Ordner (eine aktive Datei per Radio).
 *
 * @package BuergerbusMitteilungen
 */

if (! defined('ABSPATH')) {
    exit;
}

require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';

/**
 * @extends WP_List_Table
 */
class BB_Mitteilung_Csv_Files_List_Table extends WP_List_Table {

    /** @var string */
    private $active_basename;

    /** @var string */
    private $default_basename;

    /** @var bool */
    private $active_matched = false;

    /**
     * @param string    $active_basename  Gespeicherte Option (basename).
     * @param string    $default_basename Fallback, wenn keine Option passt.
     * @param WP_Screen $screen           Aktuelle Admin-Seite.
     */
    public function __construct($active_basename, $default_basename, WP_Screen $screen) {
        $this->active_basename  = $active_basename;
        $this->default_basename = $default_basename;

        parent::__construct(
            array(
                'singular' => 'bb_mitteilung_csv_file',
                'plural'   => 'bb_mitteilung_csv_files',
                'ajax'     => false,
                'screen'   => $screen,
            )
        );
    }

    public function get_columns() {
        return array(
            'cb'     => '<span class="screen-reader-text">' . esc_html__('Auswahl', 'buergerbus-mitteilungen') . '</span>',
            'title'  => __('Datei', 'buergerbus-mitteilungen'),
            'author' => __('Größe', 'buergerbus-mitteilungen'),
            'date'   => __('Geändert', 'buergerbus-mitteilungen'),
        );
    }

    protected function get_sortable_columns() {
        return array(
            'title'  => array(
                'bb_csv_title',
                false,
                '',
                __('Tabelle sortiert nach Dateiname.', 'buergerbus-mitteilungen'),
                false,
            ),
            'author' => array(
                'bb_csv_size',
                true,
                '',
                __('Tabelle sortiert nach Dateigröße.', 'buergerbus-mitteilungen'),
                false,
            ),
            'date'   => array(
                'bb_csv_date',
                true,
                '',
                __('Tabelle sortiert nach Änderungsdatum.', 'buergerbus-mitteilungen'),
                false,
            ),
        );
    }

    /**
     * Wie WP_List_Table::get_column_info — nur für die Sortable-Spalten-Struktur.
     *
     * @param array $sortable_columns Roh-Array aus get_sortable_columns + Filter.
     * @return array
     */
    protected function normalize_sortable_columns($sortable_columns) {
        $sortable = array();

        foreach ($sortable_columns as $id => $data) {
            if (empty($data)) {
                continue;
            }

            $data = (array) $data;

            if (! isset($data[1])) {
                $data[1] = false;
            }
            if (! isset($data[2])) {
                $data[2] = '';
            }
            if (! isset($data[3])) {
                $data[3] = '';
            }
            if (! isset($data[4])) {
                $data[4] = false;
            }

            $sortable[ $id ] = $data;
        }

        return $sortable;
    }

    public function prepare_items() {
        $this->items = bb_mitteilung_list_import_upload_csv_files();

        $this->active_matched = false;
        foreach ($this->items as $row) {
            if ($this->active_basename === $row['basename']) {
                $this->active_matched = true;
                break;
            }
        }

        $allowed_orderby = array( 'bb_csv_title', 'bb_csv_size', 'bb_csv_date' );
        $req_orderby     = isset($_GET['orderby']) ? sanitize_text_field(wp_unslash((string) $_GET['orderby'])) : '';
        $req_order       = (isset($_GET['order']) && 'desc' === strtolower((string) $_GET['order'])) ? 'desc' : 'asc';

        if ($req_orderby !== '' && in_array($req_orderby, $allowed_orderby, true)) {
            usort(
                $this->items,
                static function ($a, $b) use ($req_orderby, $req_order) {
                    if ('bb_csv_title' === $req_orderby) {
                        $cmp = strnatcasecmp((string) $a['basename'], (string) $b['basename']);
                    } elseif ('bb_csv_size' === $req_orderby) {
                        $cmp = ((int) $a['size']) <=> ((int) $b['size']);
                    } else {
                        $cmp = ((int) $a['mtime']) <=> ((int) $b['mtime']);
                    }

                    return 'desc' === $req_order ? -$cmp : $cmp;
                }
            );
        }

        $columns  = $this->get_columns();
        $hidden   = array();
        $sortable = $this->get_sortable_columns();
        /** This filter is documented in wp-admin/includes/class-wp-list-table.php */
        $sortable = apply_filters("manage_{$this->screen->id}_sortable_columns", $sortable);
        $sortable = $this->normalize_sortable_columns($sortable);
        $primary  = 'title';
        $this->_column_headers = array( $columns, $hidden, $sortable, $primary );
    }

    /**
     * Wie WP_List_Table::print_column_headers, aber ohne „Alle auswählen“ in der cb-Spalte (Radio statt Checkbox).
     *
     * @param bool $with_id Ob id-Attribute gesetzt werden.
     */
    public function print_column_headers($with_id = true) {
        list( $columns, $hidden, $sortable, $primary ) = $this->get_column_info();

        $current_url = set_url_scheme('http://' . $_SERVER['HTTP_HOST'] . $_SERVER['REQUEST_URI']);
        $current_url = remove_query_arg('paged', $current_url);

        if (isset($_GET['orderby'])) {
            $current_orderby = sanitize_text_field(wp_unslash((string) $_GET['orderby']));
        } else {
            $current_orderby = '';
        }

        if (isset($_GET['order']) && 'desc' === $_GET['order']) {
            $current_order = 'desc';
        } else {
            $current_order = 'asc';
        }

        foreach ($columns as $column_key => $column_display_name) {
            $class          = array( 'manage-column', 'column-' . $column_key );
            $aria_sort_attr = '';
            $abbr_attr      = '';
            $order_text     = '';

            if (in_array($column_key, $hidden, true)) {
                $class[] = 'hidden';
            }

            if ('cb' === $column_key) {
                $class[] = 'check-column';
            } elseif (in_array($column_key, array( 'posts', 'comments', 'links' ), true)) {
                $class[] = 'num';
            }

            if ($column_key === $primary) {
                $class[] = 'column-primary';
            }

            if (isset($sortable[ $column_key ])) {
                $orderby       = isset($sortable[ $column_key ][0]) ? $sortable[ $column_key ][0] : '';
                $desc_first    = isset($sortable[ $column_key ][1]) ? $sortable[ $column_key ][1] : false;
                $abbr          = isset($sortable[ $column_key ][2]) ? $sortable[ $column_key ][2] : '';
                $initial_order = isset($sortable[ $column_key ][4]) ? $sortable[ $column_key ][4] : false;

                if ('' === $current_orderby && $initial_order) {
                    $current_orderby = $orderby;
                    $current_order   = $initial_order;
                }

                if ($current_orderby === $orderby) {
                    if ('asc' === $current_order) {
                        $order          = 'desc';
                        $aria_sort_attr = ' aria-sort="ascending"';
                    } else {
                        $order          = 'asc';
                        $aria_sort_attr = ' aria-sort="descending"';
                    }

                    $class[] = 'sorted';
                    $class[] = $current_order;
                } else {
                    $order = strtolower((string) $desc_first);

                    if (! in_array($order, array( 'desc', 'asc' ), true)) {
                        $order = $desc_first ? 'desc' : 'asc';
                    }

                    $class[] = 'sortable';
                    $class[] = 'desc' === $order ? 'asc' : 'desc';

                    /* translators: Hidden accessibility text. */
                    $asc_text   = __('Sort ascending.');
                    /* translators: Hidden accessibility text. */
                    $desc_text  = __('Sort descending.');
                    $order_text = 'asc' === $order ? $asc_text : $desc_text;
                }

                if ('' !== $order_text) {
                    $order_text = ' <span class="screen-reader-text">' . $order_text . '</span>';
                }

                $abbr_attr = $abbr ? ' abbr="' . esc_attr($abbr) . '"' : '';

                $column_display_name = sprintf(
                    '<a href="%1$s">' .
                        '<span>%2$s</span>' .
                        '<span class="sorting-indicators">' .
                            '<span class="sorting-indicator asc" aria-hidden="true"></span>' .
                            '<span class="sorting-indicator desc" aria-hidden="true"></span>' .
                        '</span>' .
                        '%3$s' .
                    '</a>',
                    esc_url(add_query_arg(compact('orderby', 'order'), $current_url)),
                    $column_display_name,
                    $order_text
                );
            }

            $tag        = ('cb' === $column_key) ? 'td' : 'th';
            $scope      = ('th' === $tag) ? 'scope="col"' : '';
            $id         = $with_id ? "id='" . $column_key . "'" : '';
            $class_attr = "class='" . implode(' ', $class) . "'";

            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wie WP_List_Table: cb enthält Markup, sortierbare Spalten enthalten <a>.
            echo "<$tag $scope $id $class_attr $aria_sort_attr $abbr_attr>$column_display_name</$tag>";
        }
    }

    protected function get_table_classes() {
        $classes   = parent::get_table_classes();
        $classes[] = 'bb-mitteilung-csv-import';

        return $classes;
    }

    protected function display_tablenav($which) {
        unset($which);
    }

    protected function handle_row_actions($item, $column_name, $primary) {
        unset($item, $column_name, $primary);

        return '';
    }

    protected function column_cb($item) {
        $bn  = $item['basename'];
        $id  = 'bb_mitteilung_csv_' . sanitize_html_class($bn);
        $chk = ($this->active_basename === $bn) || (! $this->active_matched && $bn === $this->default_basename);

        return sprintf(
            '<input type="radio" name="bb_mitteilung_active_upload_csv" id="%s" value="%s" %s />',
            esc_attr($id),
            esc_attr($bn),
            checked($chk, true, false)
        );
    }

    protected function column_title($item) {
        $bn = $item['basename'];
        $id = 'bb_mitteilung_csv_' . sanitize_html_class($bn);

        return sprintf(
            '<label for="%s">%s</label>',
            esc_attr($id),
            esc_html($bn)
        );
    }

    protected function column_author($item) {
        return esc_html(size_format($item['size']));
    }

    protected function column_date($item) {
        return esc_html(
            date_i18n(
                get_option('date_format') . ' ' . get_option('time_format'),
                $item['mtime']
            )
        );
    }
}
