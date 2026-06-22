<?php
defined( 'ABSPATH' ) || exit;

class Drinko_Crawler_Admin {

    public static function init(): void {
        add_action( 'admin_menu',               [ __CLASS__, 'menu' ] );
        add_action( 'admin_enqueue_scripts',    [ __CLASS__, 'assets' ] );
        add_action( 'wp_ajax_drinko_get_cats',     [ __CLASS__, 'ajax_get_cats' ] );
        add_action( 'wp_ajax_drinko_run_crawl',    [ __CLASS__, 'ajax_run_crawl' ] );
        add_action( 'wp_ajax_drinko_import_row',   [ __CLASS__, 'ajax_import_row' ] );
        add_action( 'wp_ajax_drinko_update_price', [ __CLASS__, 'ajax_update_price' ] );
        add_action( 'wp_ajax_drinko_dismiss_row',  [ __CLASS__, 'ajax_dismiss_row' ] );
        add_action( 'wp_ajax_drinko_delete_row',   [ __CLASS__, 'ajax_delete_row' ] );
        add_action( 'wp_ajax_drinko_clear_results',[ __CLASS__, 'ajax_clear_results' ] );
        add_action( 'wp_ajax_drinko_bulk_delete',   [ __CLASS__, 'ajax_bulk_delete' ] );
        add_action( 'wp_ajax_drinko_bulk_import',   [ __CLASS__, 'ajax_bulk_import' ] );

        // Garantir colunas da tabela (1x por dia via transient)
        if ( ! get_transient( 'drinko_db_upgraded' ) ) {
            Drinko_Importer::create_table();
            set_transient( 'drinko_db_upgraded', 1, DAY_IN_SECONDS );
        }
    }

    public static function activate(): void {
        Drinko_Importer::create_table();
    }

    public static function deactivate(): void {}

    public static function menu(): void {
        add_menu_page(
            'Drinko Crawler', 'Drinko Crawler', 'manage_options',
            'drinko-crawler', [ __CLASS__, 'page_main' ], 'dashicons-update', 56
        );
        add_submenu_page( 'drinko-crawler', 'Resultados', 'Resultados', 'manage_options', 'drinko-crawler-results', [ __CLASS__, 'page_results' ] );
        add_submenu_page( 'drinko-crawler', 'Lojas & Redes', 'Lojas & Redes', 'manage_options', 'drinko-crawler-shops', [ __CLASS__, 'page_shops' ] );
        add_submenu_page( 'drinko-crawler', 'Importar Feed', 'Importar Feed', 'manage_options', 'drinko-crawler-feed', [ __CLASS__, 'page_feed' ] );
    }

    public static function assets( string $hook ): void {
        if ( ! in_array( $hook, [
            'toplevel_page_drinko-crawler',
            'drinko-crawler_page_drinko-crawler-results',
            'drinko-crawler_page_drinko-crawler-shops',
            'drinko-crawler_page_drinko-crawler-feed',
        ], true ) ) return;

        wp_enqueue_style( 'drinko-crawler', DRINKO_CRAWLER_URL . 'assets/css/admin.css', [], DRINKO_CRAWLER_VERSION );

        // Registra o handle sem enfileirar o arquivo externo — o JS é injetado inline
        // para não ser afetado pelo LiteSpeed Cache JS Combine.
        wp_register_script( 'drinko-crawler', false, [ 'jquery' ], DRINKO_CRAWLER_VERSION, true );
        wp_enqueue_script( 'drinko-crawler' );
        wp_localize_script( 'drinko-crawler', 'DrinkoCrawler', [
            'ajax_url' => admin_url( 'admin-ajax.php' ),
            'nonce'    => wp_create_nonce( 'drinko_crawler' ),
            'lojas'    => array_keys( Drinko_Stores::all() ),
        ] );
        // Injeta o JS diretamente no HTML — imune a cache de bundle
        $js_file = DRINKO_CRAWLER_DIR . 'assets/js/admin.js';
        if ( file_exists( $js_file ) ) {
            wp_add_inline_script( 'drinko-crawler', file_get_contents( $js_file ) );
        }
    }

    // ── Página principal ──────────────────────────────────────────────────────

    public static function page_main(): void {
        $lojas = Drinko_Stores::all();
        $conts = Drinko_Importer::contagens();
        ?>
        <div class="wrap drinko-wrap">
            <h1>🍷 Drinko Crawler</h1>
            <div class="drinko-stats">
                <div class="stat-box stat-novo"><span class="stat-num"><?= (int)( $conts['novo'] ?? 0 ) ?></span><span class="stat-label">Novos</span></div>
                <div class="stat-box stat-preco"><span class="stat-num"><?= (int)( $conts['preco_mudou'] ?? 0 ) ?></span><span class="stat-label">Preço mudou</span></div>
                <div class="stat-box stat-importado"><span class="stat-num"><?= (int)( $conts['importado'] ?? 0 ) ?></span><span class="stat-label">Importados</span></div>
                <div class="stat-box stat-ignorado"><span class="stat-num"><?= (int)( $conts['ignorado'] ?? 0 ) ?></span><span class="stat-label">Ignorados</span></div>
            </div>
            <div class="drinko-panel">
                <h2>Iniciar crawl</h2>
                <div class="drinko-form">
                    <label>Loja
                        <select id="dc-loja">
                            <?php foreach ( $lojas as $key => $cfg ) : ?>
                                <option value="<?= esc_attr( $key ) ?>"><?= esc_html( $cfg['label'] ) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>Categorias
                        <select id="dc-categoria"><option value="all">Todas</option></select>
                    </label>
                    <label>Páginas por categoria
                        <input type="number" id="dc-paginas" value="5" min="1" max="50" style="width:70px">
                    </label>
                    <label>URL específica (opcional)
                        <input type="url" id="dc-url" placeholder="https://www.wine.com.br/vinhos/tintos/" style="width:360px">
                    </label>
                    <button id="dc-run" class="button button-primary button-large">▶ Iniciar Crawl</button>
                    <button id="dc-stop" class="button button-secondary button-large" style="display:none">⏹ Parar</button>
                </div>
                <div id="dc-progress" style="display:none">
                    <div class="dc-progress-bar"><div id="dc-bar"></div></div>
                    <p id="dc-status">Iniciando…</p>
                </div>
                <div id="dc-log" class="drinko-log"></div>
            </div>
            <p style="margin-top:16px">
                <a href="<?= esc_url( admin_url( 'admin.php?page=drinko-crawler-results' ) ) ?>" class="button">Ver todos os resultados →</a>
                <button id="dc-clear" class="button button-secondary" style="margin-left:8px">Limpar resultados antigos</button>
            </p>
        </div>
        <?php
    }

    // ── Página de resultados ──────────────────────────────────────────────────

    public static function page_results(): void {
        global $wpdb;
        $table = $wpdb->prefix . 'drinko_crawl_results';

        $lojas         = Drinko_Stores::all();
        $filtro_status = sanitize_text_field( $_GET['status'] ?? '' );
        $filtro_loja   = sanitize_text_field( $_GET['loja']   ?? '' );
        $paged         = max( 1, (int) ( $_GET['paged'] ?? 1 ) );
        $per_page      = 40;
        $offset        = ( $paged - 1 ) * $per_page;
        $conts         = Drinko_Importer::contagens();

        // Total filtrado para paginação
        $where_parts = [];
        $where_vals  = [];
        if ( $filtro_status ) { $where_parts[] = 'status = %s'; $where_vals[] = $filtro_status; }
        if ( $filtro_loja )   { $where_parts[] = 'loja = %s';   $where_vals[] = $filtro_loja; }
        $where_sql = $where_parts ? 'WHERE ' . implode( ' AND ', $where_parts ) : '';

        if ( $where_vals ) {
            $total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} {$where_sql}", ...$where_vals ) );
        } else {
            $total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
        }

        $total_pages = max( 1, (int) ceil( $total / $per_page ) );
        $rows        = Drinko_Importer::busca( $filtro_status, $filtro_loja, $per_page, $offset );

        // URL base para paginação (preserva filtros)
        $base_url = add_query_arg( array_filter( [
            'page'   => 'drinko-crawler-results',
            'status' => $filtro_status,
            'loja'   => $filtro_loja,
        ] ), admin_url( 'admin.php' ) );
        ?>
        <div class="wrap drinko-wrap">
            <h1>📋 Resultados do Crawl</h1>

            <div class="drinko-filters">
                <a href="<?= esc_url( add_query_arg( [ 'status' => '', 'loja' => '', 'paged' => 1 ], $base_url ) ) ?>"
                   class="<?= ! $filtro_status ? 'active' : '' ?>">
                   Todos (<?= array_sum( $conts ) ?>)
                </a>
                <?php foreach ( [ 'novo' => 'Novos', 'preco_mudou' => 'Preço mudou', 'importado' => 'Importados', 'ignorado' => 'Ignorados' ] as $s => $label ) : ?>
                    <a href="<?= esc_url( add_query_arg( [ 'status' => $s, 'paged' => 1 ], $base_url ) ) ?>"
                       class="<?= $filtro_status === $s ? 'active' : '' ?>">
                       <?= esc_html( $label ) ?> (<?= (int)( $conts[ $s ] ?? 0 ) ?>)
                    </a>
                <?php endforeach; ?>
                <select id="dc-filter-loja" onchange="location.href=this.value">
                    <option value="<?= esc_url( add_query_arg( [ 'loja' => '', 'paged' => 1 ], $base_url ) ) ?>">Todas as lojas</option>
                    <?php foreach ( $lojas as $key => $cfg ) : ?>
                        <option value="<?= esc_url( add_query_arg( [ 'loja' => $key, 'paged' => 1 ], $base_url ) ) ?>"
                            <?= selected( $filtro_loja, $key, false ) ?>>
                            <?= esc_html( $cfg['label'] ) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <?php if ( $total > $per_page ) : ?>
            <div class="tablenav top" style="margin-bottom:8px">
                <div class="tablenav-pages">
                    <span class="displaying-num"><?= $total ?> itens</span>
                    <span class="pagination-links">
                        <?php if ( $paged > 1 ) : ?>
                            <a class="first-page button" href="<?= esc_url( add_query_arg( 'paged', 1, $base_url ) ) ?>">«</a>
                            <a class="prev-page button" href="<?= esc_url( add_query_arg( 'paged', $paged - 1, $base_url ) ) ?>">‹</a>
                        <?php else : ?>
                            <span class="first-page button disabled">«</span>
                            <span class="prev-page button disabled">‹</span>
                        <?php endif; ?>
                        <span class="paging-input">
                            <span class="tablenav-paging-text"><?= $paged ?> de <span class="total-pages"><?= $total_pages ?></span></span>
                        </span>
                        <?php if ( $paged < $total_pages ) : ?>
                            <a class="next-page button" href="<?= esc_url( add_query_arg( 'paged', $paged + 1, $base_url ) ) ?>">›</a>
                            <a class="last-page button" href="<?= esc_url( add_query_arg( 'paged', $total_pages, $base_url ) ) ?>">»</a>
                        <?php else : ?>
                            <span class="next-page button disabled">›</span>
                            <span class="last-page button disabled">»</span>
                        <?php endif; ?>
                    </span>
                </div>
            </div>
            <?php endif; ?>

            <div id="dc-bulk-bar" style="display:none;margin:8px 0;padding:8px 12px;background:#fff;border:1px solid #c3c4c7;border-radius:3px;align-items:center;gap:10px">
                <span id="dc-bulk-count" style="font-weight:600">0 selecionados</span>
                <button id="dc-bulk-import" class="button button-primary">✚ Importar selecionados</button>
                <button id="dc-bulk-delete" class="button" style="color:#b32d2e">🗑 Apagar selecionados</button>
                <span id="dc-bulk-status" style="color:#666;font-size:12px"></span>
            </div>

            <table class="widefat fixed striped drinko-table">
                <thead>
                    <tr>
                        <th style="width:28px"><input type="checkbox" id="dc-check-all" title="Selecionar todos"></th>
                        <th style="width:36px">#</th>
                        <th style="width:80px">Loja</th>
                        <th style="width:80px">ID</th>
                        <th>Produto</th>
                        <th style="width:120px">Categoria</th>
                        <th style="width:90px">Preço ant.</th>
                        <th style="width:90px">Preço novo</th>
                        <th style="width:80px">Status</th>
                        <th style="width:200px">Ações</th>
                    </tr>
                </thead>
                <tbody>
                <?php if ( empty( $rows ) ) : ?>
                    <tr><td colspan="10" style="text-align:center;padding:24px">Nenhum resultado encontrado.</td></tr>
                <?php else : ?>
                    <?php foreach ( $rows as $r ) :
                        $preco_ant = $r['sale_price_anterior'] ?? '';
                        $preco_nov = $r['sale_price'] ?? '';
                        $diff_cls  = '';
                        if ( $r['status'] === 'preco_mudou' ) {
                            $diff_cls = (float) $preco_nov < (float) $preco_ant ? 'preco-caiu' : 'preco-subiu';
                        }
                    ?>
                    <tr class="dc-row status-<?= esc_attr( $r['status'] ) ?>" data-id="<?= (int) $r['id'] ?>">
                        <td><input type="checkbox" class="dc-check-row" value="<?= (int) $r['id'] ?>"></td>
                        <td><?= (int) $r['id'] ?></td>
                        <td><span class="dc-loja dc-loja-<?= esc_attr( $r['loja'] ) ?>"><?= esc_html( $r['loja'] ) ?></span></td>
                        <td><code><?= esc_html( $r['id_shop'] ?? $r['id_composto'] ?? '' ) ?></code></td>
                        <td>
                            <strong><?= esc_html( $r['post_title'] ) ?></strong>
                            <?php if ( ! empty( $r['url_shop'] ) ) : ?>
                                <br><a href="<?= esc_url( $r['url_shop'] ) ?>" target="_blank" style="font-size:11px">↗ Ver na loja</a>
                            <?php elseif ( ! empty( $r['id_composto'] ) ) : ?>
                                <br><small style="color:#999"><?= esc_html( $r['id_composto'] ) ?></small>
                            <?php endif; ?>
                            <?php if ( ! empty( $r['wp_post_id'] ) ) : ?>
                                <br><a href="<?= esc_url( get_edit_post_link( $r['wp_post_id'] ) ) ?>" target="_blank" style="font-size:11px">Editar produto →</a>
                            <?php endif; ?>
                        </td>
                        <td><small><?= esc_html( $r['tax_product_cat'] ?? '' ) ?></small></td>
                        <td class="<?= esc_attr( $diff_cls ) ?>"><?= $preco_ant ? 'R$ ' . esc_html( $preco_ant ) : '—' ?></td>
                        <td class="<?= esc_attr( $diff_cls ) ?>"><?= $preco_nov ? 'R$ ' . esc_html( $preco_nov ) : '—' ?></td>
                        <td><span class="dc-badge dc-badge-<?= esc_attr( $r['status'] ) ?>"><?= esc_html( $r['status'] ) ?></span></td>
                        <td class="dc-actions">
                            <?php if ( $r['status'] === 'novo' ) : ?>
                                <button class="button button-small button-primary dc-import" data-id="<?= (int) $r['id'] ?>">✚ Importar</button>
                            <?php elseif ( $r['status'] === 'preco_mudou' ) : ?>
                                <button class="button button-small dc-update-price" data-id="<?= (int) $r['id'] ?>">↺ Atualizar preço</button>
                            <?php elseif ( $r['status'] === 'importado' && ! empty( $r['wp_post_id'] ) ) : ?>
                                <a href="<?= esc_url( get_edit_post_link( $r['wp_post_id'], 'raw' ) ) ?>" class="button button-small" target="_blank">✎ Editar</a>
                            <?php endif; ?>
                            <button class="button button-small dc-dismiss" data-id="<?= (int) $r['id'] ?>" title="Marcar como ignorado">✕</button>
                            <button class="button button-small dc-delete" data-id="<?= (int) $r['id'] ?>" title="Apagar da lista" style="color:#b32d2e">🗑</button>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>

            <?php if ( $total > $per_page ) : ?>
            <div class="tablenav bottom" style="margin-top:8px">
                <div class="tablenav-pages">
                    <span class="displaying-num"><?= $total ?> itens — página <?= $paged ?> de <?= $total_pages ?></span>
                    <span class="pagination-links">
                        <?php if ( $paged > 1 ) : ?>
                            <a class="first-page button" href="<?= esc_url( add_query_arg( 'paged', 1, $base_url ) ) ?>">«</a>
                            <a class="prev-page button" href="<?= esc_url( add_query_arg( 'paged', $paged - 1, $base_url ) ) ?>">‹</a>
                        <?php else : ?>
                            <span class="first-page button disabled">«</span>
                            <span class="prev-page button disabled">‹</span>
                        <?php endif; ?>
                        <?php if ( $paged < $total_pages ) : ?>
                            <a class="next-page button" href="<?= esc_url( add_query_arg( 'paged', $paged + 1, $base_url ) ) ?>">›</a>
                            <a class="last-page button" href="<?= esc_url( add_query_arg( 'paged', $total_pages, $base_url ) ) ?>">»</a>
                        <?php else : ?>
                            <span class="next-page button disabled">›</span>
                            <span class="last-page button disabled">»</span>
                        <?php endif; ?>
                    </span>
                </div>
            </div>
            <?php endif; ?>

            <div id="dc-result-msg" style="margin-top:8px"></div>
        </div>
        <?php
    }

    // ── Página Lojas & Redes ──────────────────────────────────────────────────

    public static function page_shops(): void {
        if ( isset( $_POST['drinko_shops_nonce'] ) && wp_verify_nonce( $_POST['drinko_shops_nonce'], 'drinko_shops_save' ) && current_user_can( 'manage_options' ) ) {

            $action = sanitize_text_field( $_POST['drinko_action'] ?? '' );

            if ( $action === 'save_network' ) {
                $networks = Drinko_Stores::get_networks();
                $key      = sanitize_key( $_POST['net_key'] ?? '' );
                $orig_key = sanitize_key( $_POST['net_orig_key'] ?? '' );
                $label    = sanitize_text_field( $_POST['net_label'] ?? '' );
                $template = sanitize_text_field( $_POST['net_template'] ?? '' );
                if ( $key && $label && $template ) {
                    if ( $orig_key && $orig_key !== $key ) unset( $networks[ $orig_key ] );
                    $networks[ $key ] = [ 'label' => $label, 'url_template' => $template ];
                    update_option( 'drinko_networks', $networks );
                }
            }
            if ( $action === 'delete_network' ) {
                $networks = Drinko_Stores::get_networks();
                $key      = sanitize_key( $_POST['net_key'] ?? '' );
                unset( $networks[ $key ] );
                update_option( 'drinko_networks', $networks );
            }
            if ( $action === 'save_affid' ) {
                update_option( 'drinko_affid', sanitize_text_field( $_POST['affid'] ?? '' ) );
            }
            if ( $action === 'save_anthropic_key' ) {
                $key = trim( sanitize_text_field( $_POST['anthropic_key'] ?? '' ) );
                if ( $key ) update_option( 'drinko_anthropic_key', $key );
            }
            if ( $action === 'save_store' ) {
                $raw      = get_option( 'drinko_stores_raw', [] ) ?: Drinko_Stores::get_stores_raw_public();
                $key      = sanitize_key( $_POST['store_key'] ?? '' );
                $orig_key = sanitize_key( $_POST['store_orig_key'] ?? '' );
                $cats     = [];
                foreach ( explode( "\n", $_POST['store_cats'] ?? '' ) as $line ) {
                    $line = trim( $line );
                    if ( ! $line ) continue;
                    // Usa ÚLTIMO > como separador (suporta labels com >, ex: "Vinhos > Tintos > /path/")
                    $pos = strrpos( $line, '>' );
                    if ( $pos !== false ) {
                        $cl = trim( substr( $line, 0, $pos ) );
                        $cp = trim( substr( $line, $pos + 1 ) );
                        if ( $cl && $cp ) $cats[ $cl ] = $cp;
                    }
                }
                $store = [
                    'label'       => sanitize_text_field( $_POST['store_label']      ?? '' ),
                    'base_url'    => esc_url_raw( $_POST['store_base_url']            ?? '' ),
                    'network'     => sanitize_key( $_POST['store_network']            ?? '' ),
                    'mid'         => sanitize_text_field( $_POST['store_mid']         ?? '' ),
                    'clickref'    => sanitize_text_field( $_POST['store_clickref']    ?? 'drinko' ),
                    'categorias'  => $cats,
                    'paginacao'   => sanitize_key( $_POST['store_paginacao']          ?? 'query' ),
                    'param_page'  => sanitize_text_field( $_POST['store_param']       ?? 'page' ),
                    'img_auto'    => ! empty( $_POST['store_img_auto'] ),
                    'img_pattern' => sanitize_text_field( $_POST['store_img_pattern'] ?? '' ),
                ];
                if ( $key && $store['label'] ) {
                    if ( $orig_key && $orig_key !== $key ) unset( $raw[ $orig_key ] );
                    $raw[ $key ] = $store;
                    update_option( 'drinko_stores_raw', $raw );
                }
            }
            if ( $action === 'delete_store' ) {
                $raw = get_option( 'drinko_stores_raw', [] ) ?: Drinko_Stores::get_stores_raw_public();
                $key = sanitize_key( $_POST['store_key'] ?? '' );
                unset( $raw[ $key ] );
                update_option( 'drinko_stores_raw', $raw );
            }

            wp_redirect( admin_url( 'admin.php?page=drinko-crawler-shops&saved=1' ) );
            exit;
        }

        $lojas        = Drinko_Stores::all();
        $networks     = Drinko_Stores::get_networks();
        $affid        = Drinko_Stores::get_affid();
        $edit_store   = sanitize_key( $_GET['edit_store']   ?? '' );
        $edit_network = sanitize_key( $_GET['edit_network'] ?? '' );
        $edit_cfg     = $lojas[ $edit_store ]      ?? null;
        $edit_net     = $networks[ $edit_network ] ?? null;
        $saved        = ! empty( $_GET['saved'] );
        $nf           = '<input type="hidden" name="drinko_shops_nonce" value="' . esc_attr( wp_create_nonce( 'drinko_shops_save' ) ) . '">';
        ?>
        <div class="wrap drinko-wrap">
        <h1>&#127978; Lojas &amp; Redes de Afiliação</h1>
        <?php if ( $saved ) : ?><div class="notice notice-success is-dismissible"><p>&#10003; Salvo com sucesso.</p></div><?php endif; ?>

        <div class="drinko-panel" style="margin-bottom:8px;padding:16px 20px">
            <form method="post"><?= $nf ?><input type="hidden" name="drinko_action" value="save_affid">
                <label style="display:flex;align-items:center;gap:12px;font-weight:600">
                    Affid global: <input type="text" name="affid" value="<?= esc_attr( $affid ) ?>" style="width:160px;font-family:monospace">
                    <button type="submit" class="button button-primary">Salvar affid</button>
                </label>
            </form>
        </div>

        <div class="drinko-panel" style="margin-bottom:8px;padding:16px 20px">
            <form method="post"><?= $nf ?><input type="hidden" name="drinko_action" value="save_anthropic_key">
                <label style="display:flex;align-items:center;gap:12px;font-weight:600">
                    🤖 Anthropic API Key:
                    <?php $ant_key = get_option( 'drinko_anthropic_key', '' ); ?>
                    <input type="password" name="anthropic_key"
                           value="<?= esc_attr( $ant_key ) ?>"
                           placeholder="sk-ant-..."
                           style="width:340px;font-family:monospace">
                    <button type="submit" class="button button-primary">Salvar key</button>
                </label>
                <?php if ( $ant_key ) : ?>
                <p style="margin:6px 0 0;color:#46b450;font-size:12px">&#10003; Key configurada — descrições geradas via Claude na importação.</p>
                <?php else : ?>
                <p style="margin:6px 0 0;color:#666;font-size:12px">Sem key: fórmula padrão (país + uvas). Obtenha em <a href="https://console.anthropic.com" target="_blank">console.anthropic.com</a>.</p>
                <?php endif; ?>
            </form>
        </div>

        <h2 style="margin-top:32px">Redes de afiliação <a href="<?= esc_url( add_query_arg( 'edit_network', '__new__' ) ) ?>" class="page-title-action">+ Nova rede</a></h2>
        <?php if ( $edit_network ) : ?>
        <div class="drinko-panel" style="margin-bottom:24px;padding:20px">
            <h3 style="margin-top:0"><?= $edit_network === '__new__' ? 'Nova rede' : 'Editar rede: ' . esc_html( $edit_network ) ?></h3>
            <form method="post"><?= $nf ?>
                <input type="hidden" name="drinko_action" value="save_network">
                <input type="hidden" name="net_orig_key" value="<?= esc_attr( $edit_network === '__new__' ? '' : $edit_network ) ?>">
                <table class="form-table"><tbody>
                    <tr><th>Chave</th><td><input type="text" name="net_key" required style="width:200px;font-family:monospace" value="<?= esc_attr( $edit_network === '__new__' ? '' : $edit_network ) ?>"></td></tr>
                    <tr><th>Nome</th><td><input type="text" name="net_label" required style="width:300px" value="<?= esc_attr( $edit_net['label'] ?? '' ) ?>"></td></tr>
                    <tr><th>Template da URL<br><small style="font-weight:400">Placeholders: <code>{MID}</code> <code>{AFFID}</code> <code>{URL}</code> <code>{CLICKREF}</code></small></th>
                        <td><textarea name="net_template" required rows="3" style="width:560px;font-family:monospace;font-size:12px"><?= esc_textarea( $edit_net['url_template'] ?? '' ) ?></textarea></td></tr>
                </tbody></table>
                <p><button type="submit" class="button button-primary">Salvar rede</button>
                <a href="<?= esc_url( remove_query_arg( 'edit_network' ) ) ?>" class="button">Cancelar</a></p>
            </form>
        </div>
        <?php endif; ?>
        <table class="widefat striped" style="max-width:960px;margin-bottom:8px">
            <thead><tr><th style="width:110px">Chave</th><th style="width:180px">Nome</th><th>Template</th><th style="width:120px">Ações</th></tr></thead>
            <tbody>
            <?php foreach ( $networks as $key => $net ) : ?>
                <tr>
                    <td><code><?= esc_html( $key ) ?></code></td>
                    <td><?= esc_html( $net['label'] ) ?></td>
                    <td><code style="font-size:11px;word-break:break-all;color:#444"><?= esc_html( $net['url_template'] ) ?></code></td>
                    <td>
                        <a href="<?= esc_url( add_query_arg( 'edit_network', $key ) ) ?>" class="button button-small">Editar</a>
                        <form method="post" style="display:inline" onsubmit="return confirm('Excluir rede <?= esc_js( $key ) ?>?')"><?= $nf ?>
                            <input type="hidden" name="drinko_action" value="delete_network">
                            <input type="hidden" name="net_key" value="<?= esc_attr( $key ) ?>">
                            <button type="submit" class="button button-small" style="color:#b32d2e">Excluir</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <p style="color:#666;font-size:12px;margin-bottom:40px"><code>{AFFID}</code> = <?= esc_html( $affid ) ?> &nbsp;|&nbsp; <code>{URL}</code> = URL do produto &nbsp;|&nbsp; <code>{MID}</code> = ID do merchant &nbsp;|&nbsp; <code>{CLICKREF}</code> = subid</p>

        <h2 style="margin-top:8px">Lojas <a href="<?= esc_url( add_query_arg( 'edit_store', '__new__' ) ) ?>" class="page-title-action">+ Nova loja</a></h2>
        <?php if ( $edit_store ) : ?>
        <div class="drinko-panel" style="margin-bottom:24px;padding:20px">
            <h3 style="margin-top:0"><?= $edit_store === '__new__' ? 'Nova loja' : 'Editar loja: ' . esc_html( $edit_store ) ?></h3>
            <?php
            $cats_str = '';
            if ( $edit_cfg && ! empty( $edit_cfg['categorias'] ) ) {
                foreach ( $edit_cfg['categorias'] as $cl => $cp ) { $cats_str .= $cl . ' > ' . $cp . "\n"; }
            }
            ?>
            <form method="post"><?= $nf ?>
                <input type="hidden" name="drinko_action" value="save_store">
                <input type="hidden" name="store_orig_key" value="<?= esc_attr( $edit_store === '__new__' ? '' : $edit_store ) ?>">
                <table class="form-table"><tbody>
                    <tr><th>Chave</th><td><input type="text" name="store_key" required style="width:200px;font-family:monospace" value="<?= esc_attr( $edit_store === '__new__' ? '' : $edit_store ) ?>"></td></tr>
                    <tr><th>Nome da loja</th><td><input type="text" name="store_label" required style="width:280px" value="<?= esc_attr( $edit_cfg['label'] ?? '' ) ?>"></td></tr>
                    <tr><th>URL base</th><td><input type="url" name="store_base_url" required style="width:360px" value="<?= esc_attr( $edit_cfg['base_url'] ?? '' ) ?>"></td></tr>
                    <tr><th>Rede de afiliação</th><td>
                        <select name="store_network">
                            <?php foreach ( $networks as $nk => $nv ) : ?>
                                <option value="<?= esc_attr( $nk ) ?>" <?= ( ( $edit_cfg['network'] ?? '' ) === $nk ) ? 'selected' : '' ?>><?= esc_html( $nv['label'] ) ?> (<?= esc_html( $nk ) ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </td></tr>
                    <tr><th>MID</th><td><input type="text" name="store_mid" style="width:200px;font-family:monospace" value="<?= esc_attr( $edit_cfg['mid'] ?? '' ) ?>"></td></tr>
                    <tr><th>Clickref</th><td><input type="text" name="store_clickref" style="width:160px" value="<?= esc_attr( $edit_cfg['clickref'] ?? 'drinko' ) ?>"></td></tr>
                    <tr><th>Paginação</th><td>
                        <select name="store_paginacao">
                            <option value="query"       <?= ( ( $edit_cfg['paginacao'] ?? 'query' ) === 'query'       ) ? 'selected' : '' ?>>Query string (?param=N)</option>
                            <option value="path"        <?= ( ( $edit_cfg['paginacao'] ?? '' ) === 'path'             ) ? 'selected' : '' ?>>Path (/page/N/)</option>
                            <option value="suffix_html" <?= ( ( $edit_cfg['paginacao'] ?? '' ) === 'suffix_html'      ) ? 'selected' : '' ?>>Sufixo HTML (-pN.html)</option>
                        </select>
                        &nbsp; Parâmetro: <input type="text" name="store_param" style="width:100px;font-family:monospace" value="<?= esc_attr( $edit_cfg['param_page'] ?? 'page' ) ?>">
                    </td></tr>
                    <tr><th>Imagem automática?</th><td><label><input type="checkbox" name="store_img_auto" value="1" <?= ! empty( $edit_cfg['img_auto'] ) ? 'checked' : '' ?>> A loja fornece URL de imagem usável diretamente</label></td></tr>
                    <tr><th>Pattern de imagem</th><td><input type="text" name="store_img_pattern" style="width:460px;font-family:monospace" value="<?= esc_attr( $edit_cfg['img_pattern'] ?? '' ) ?>"><br><small style="color:#666">Use <code>{ID}</code> como placeholder para o ID do produto.</small></td></tr>
                    <tr><th>Categorias para crawl<br><small style="font-weight:400">Uma por linha: <code>Label &gt; /path/</code></small></th>
                        <td><textarea name="store_cats" rows="8" style="width:500px;font-family:monospace;font-size:12px"><?= esc_textarea( trim( $cats_str ) ) ?></textarea></td></tr>
                </tbody></table>
                <p><button type="submit" class="button button-primary button-large">Salvar loja</button>
                <a href="<?= esc_url( remove_query_arg( 'edit_store' ) ) ?>" class="button button-large">Cancelar</a></p>
            </form>
        </div>
        <?php endif; ?>
        <table class="widefat striped" style="max-width:960px;margin-bottom:40px">
            <thead><tr>
                <th style="width:90px">Chave</th><th style="width:140px">Loja</th><th style="width:110px">Rede</th>
                <th style="width:80px">MID</th><th style="width:80px">Clickref</th><th>Categorias</th>
                <th style="width:50px">Img</th><th style="width:130px">Ações</th>
            </tr></thead>
            <tbody>
            <?php foreach ( $lojas as $key => $cfg ) : ?>
                <tr>
                    <td><code><?= esc_html( $key ) ?></code></td>
                    <td><strong><?= esc_html( $cfg['label'] ) ?></strong><br><a href="<?= esc_url( $cfg['base_url'] ) ?>" target="_blank" style="font-size:11px"><?= esc_html( $cfg['base_url'] ) ?></a></td>
                    <td><?php $nk = $cfg['network'] ?? ''; ?><span title="<?= esc_attr( $nk ) ?>"><?= esc_html( isset( $networks[$nk] ) ? $networks[$nk]['label'] : $nk ) ?></span></td>
                    <td><code><?= esc_html( $cfg['mid'] ?? '—' ) ?></code></td>
                    <td><code><?= esc_html( $cfg['clickref'] ?? 'drinko' ) ?></code></td>
                    <td style="font-size:11px;color:#555"><?= esc_html( implode( ' · ', array_keys( $cfg['categorias'] ?? [] ) ) ) ?></td>
                    <td style="text-align:center"><?= ! empty( $cfg['img_auto'] ) ? '&#10003;' : '—' ?></td>
                    <td>
                        <a href="<?= esc_url( add_query_arg( 'edit_store', $key ) ) ?>" class="button button-small">Editar</a>
                        <form method="post" style="display:inline;margin-top:4px" onsubmit="return confirm('Excluir loja <?= esc_js( $key ) ?>?')"><?= $nf ?>
                            <input type="hidden" name="drinko_action" value="delete_store">
                            <input type="hidden" name="store_key" value="<?= esc_attr( $key ) ?>">
                            <button type="submit" class="button button-small" style="color:#b32d2e">Excluir</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>

        <hr style="margin:0 0 32px">
        <h2>&#128279; Testar deeplink</h2>
        <table class="form-table" style="max-width:900px"><tbody>
            <tr><th scope="row" style="width:160px">Loja</th><td>
                <select id="ds-loja" style="min-width:200px">
                <?php foreach ( $lojas as $key => $cfg ) : ?>
                    <option value="<?= esc_attr( $key ) ?>"><?= esc_html( $cfg['label'] ) ?></option>
                <?php endforeach; ?>
                </select>
            </td></tr>
            <tr><th scope="row">URL do produto</th><td>
                <input type="url" id="ds-url" style="width:520px" placeholder="https://www.wine.com.br/vinhos/...">
                &nbsp;<button type="button" class="button button-primary" onclick="dsGen()">Gerar deeplink</button>
            </td></tr>
            <tr id="ds-result-row" style="display:none"><th scope="row">Deeplink gerado</th><td>
                <div style="display:flex;gap:8px;align-items:center;margin-bottom:8px">
                    <input type="text" id="ds-out" readonly style="flex:1;font-family:monospace;font-size:12px;padding:6px 8px;background:#f9f9f9">
                    <button type="button" class="button" onclick="navigator.clipboard.writeText(document.getElementById('ds-out').value).then(function(){alert('Copiado!')})">Copiar</button>
                    <a id="ds-open" href="#" target="_blank" class="button button-secondary">Abrir &rarr;</a>
                </div>
                <p id="ds-meta" style="font-size:12px;color:#666;margin:0"></p>
            </td></tr>
        </tbody></table>
        <script>
        (function(){
            var dcLojas=<?php
                $js=[];
                foreach($lojas as $k=>$c){$js[]=['key'=>$k,'label'=>$c['label'],'deeplink'=>$c['deeplink']??'','network'=>$c['network']??'','mid'=>$c['mid']??'','clickref'=>$c['clickref']??'drinko'];}
                echo wp_json_encode($js);
            ?>;
            function getCfg(k){for(var i=0;i<dcLojas.length;i++){if(dcLojas[i].key===k)return dcLojas[i];}return null;}
            window.dsGen=function(){
                var loja=document.getElementById('ds-loja').value;
                var url=document.getElementById('ds-url').value.trim();
                if(!url){alert('Cole a URL do produto.');return;}
                var cfg=getCfg(loja);
                if(!cfg||!cfg.deeplink){alert('Loja sem deeplink configurado.');return;}
                var link=cfg.deeplink+encodeURIComponent(url);
                document.getElementById('ds-out').value=link;
                document.getElementById('ds-open').href=link;
                document.getElementById('ds-meta').textContent='Rede: '+cfg.network+' | MID: '+cfg.mid+' | Clickref: '+cfg.clickref;
                document.getElementById('ds-result-row').style.display='';
            };
            document.getElementById('ds-loja').addEventListener('change',function(){if(document.getElementById('ds-result-row').style.display!=='none')window.dsGen();});
            document.getElementById('ds-url').addEventListener('input',function(){if(document.getElementById('ds-result-row').style.display!=='none')window.dsGen();});
        })();
        </script>
        </div>
        <?php
    }

    // ── AJAX: categorias ─────────────────────────────────────────────────────

    public static function ajax_get_cats(): void {
        check_ajax_referer( 'drinko_crawler', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_die( -1 );
        $lojas = Drinko_Stores::all();
        $cats  = [];
        foreach ( $lojas as $key => $cfg ) {
            $cats[ $key ] = array_keys( $cfg['categorias'] ?? [] );
        }
        wp_send_json_success( [ 'cats' => $cats ] );
    }

    // ── AJAX: crawl ───────────────────────────────────────────────────────────

    public static function ajax_run_crawl(): void {
        check_ajax_referer( 'drinko_crawler', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Forbidden', 403 );

        $loja      = sanitize_key( $_POST['loja']      ?? '' );
        $categoria = sanitize_text_field( $_POST['categoria'] ?? 'all' );
        $paginas   = max( 1, min( 50, (int) ( $_POST['paginas'] ?? 5 ) ) );
        $url_unica = esc_url_raw( $_POST['url'] ?? '' );

        $cfg = Drinko_Stores::get( $loja );
        if ( ! $cfg ) { wp_send_json_error( 'Loja inválida.' ); return; }

        $novos = $precos = $ignorados = $erros = 0;
        $log   = [];

        $cats_crawlar = [];
        if ( $url_unica ) {
            $cats_crawlar['Vinhos'] = [ $url_unica ];
        } elseif ( $categoria === 'all' ) {
            foreach ( $cfg['categorias'] as $cat => $path ) {
                $urls = [];
                for ( $p = 1; $p <= $paginas; $p++ ) {
                    $urls[] = Drinko_Fetcher::paginated_url( $cfg, $path, $p );
                }
                $cats_crawlar[ $cat ] = $urls;
            }
        } else {
            // Busca exata primeiro, depois case-insensitive, depois por contains
            $path        = $cfg['categorias'][ $categoria ] ?? '';
            $cat_label   = $categoria;
            if ( ! $path ) {
                foreach ( $cfg['categorias'] as $lbl => $p ) {
                    if ( strcasecmp( $lbl, $categoria ) === 0
                      || stripos( $lbl, $categoria ) !== false
                      || stripos( $categoria, $lbl ) !== false ) {
                        $path      = $p;
                        $cat_label = $lbl;
                        break;
                    }
                }
            }
            if ( $path ) {
                $urls = [];
                for ( $p = 1; $p <= $paginas; $p++ ) {
                    $urls[] = Drinko_Fetcher::paginated_url( $cfg, $path, $p );
                }
                $cats_crawlar[ $cat_label ] = $urls;
            } else {
                $log[] = "⚠️ Categoria não encontrada: {$categoria} (disponíveis: " . implode( ', ', array_keys( $cfg['categorias'] ) ) . ")";
            }
        }

        foreach ( $cats_crawlar as $cat => $urls ) {
            $log[] = "📂 {$cat}";
            foreach ( $urls as $url_pag ) {
                $html = Drinko_Fetcher::get( $url_pag );
                if ( ! $html ) {
                    $log[] = "  ✗ Falha ao carregar: {$url_pag}";
                    $erros++;
                    break;
                }

                $cards = Drinko_Parser::listing( $loja, $html, $cfg['base_url'] );
                if ( empty( $cards ) ) {
                    $log[] = "  — Sem produtos em {$url_pag}, parando paginação.";
                    break;
                }

                $antes  = count( $cards );
                $cards  = array_filter( $cards, function( $c ) {
                    $nome = $c['_inline']['post_title'] ?? '';
                    return stripos( $nome, 'kit' ) === false;
                } );
                $cards  = array_values( $cards );
                $pulados = $antes - count( $cards );
                $log[] = "  → " . count( $cards ) . " produtos" . ( $pulados ? " ({$pulados} kits ignorados)" : '' );

                foreach ( $cards as $card ) {
                    if ( ! empty( $card['_inline'] ) ) {
                        $row            = array_merge(
                            array_fill_keys( array_keys( Drinko_Parser::empty_row_public() ), '' ),
                            $card['_inline']
                        );
                        $row['URLShop'] = $card['url'];
                        $row            = Drinko_Parser::finaliza_public( $row, $cfg, $loja, $cat );
                    } else {
                        $html2 = Drinko_Fetcher::get( $card['url'] );
                        if ( ! $html2 ) { $erros++; continue; }
                        $row            = Drinko_Parser::detail( $loja, $html2, $card['url'], $cfg, $cat );
                        $row['URLShop'] = $card['url'];
                    }

                    $resultado_status = Drinko_Importer::salva_resultado( $row, $loja );

                    if ( $resultado_status === 'novo' )             $novos++;
                    elseif ( $resultado_status === 'preco_atualizado' ) $precos++;
                    elseif ( $resultado_status === 'erro_insert' )  { $erros++; $log[] = '  ✗ Erro ao salvar: ' . ($row['post_title'] ?? ''); }
                    else                                             $ignorados++;
                }

                usleep( 800000 );
            }
        }

        wp_send_json_success( [
            'novos'     => $novos,
            'precos'    => $precos,
            'ignorados' => $ignorados,
            'erros'     => $erros,
            'total'     => $novos + $precos + $ignorados,
            'log'       => $log,
        ] );
    }

    // ── AJAX: importar ────────────────────────────────────────────────────────

    public static function ajax_import_row(): void {
        check_ajax_referer( 'drinko_crawler', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Forbidden', 403 );
        $id  = (int) ( $_POST['id'] ?? 0 );
        $res = Drinko_Importer::importa_produto( $id );
        $res['ok'] ? wp_send_json_success( $res ) : wp_send_json_error( $res['msg'] );
    }

    // ── AJAX: atualizar preço ─────────────────────────────────────────────────

    public static function ajax_update_price(): void {
        check_ajax_referer( 'drinko_crawler', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Forbidden', 403 );
        $id  = (int) ( $_POST['id'] ?? 0 );
        $res = Drinko_Importer::atualiza_preco( $id );
        $res['ok'] ? wp_send_json_success( $res ) : wp_send_json_error( $res['msg'] );
    }

    // ── AJAX: dispensar (marca como ignorado) ─────────────────────────────────

    public static function ajax_dismiss_row(): void {
        check_ajax_referer( 'drinko_crawler', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Forbidden', 403 );
        global $wpdb;
        $id = (int) ( $_POST['id'] ?? 0 );
        $wpdb->update( $wpdb->prefix . 'drinko_crawl_results', [ 'status' => 'ignorado' ], [ 'id' => $id ] );
        wp_send_json_success();
    }

    // ── AJAX: deletar (remove da tabela definitivamente) ──────────────────────

    public static function ajax_delete_row(): void {
        check_ajax_referer( 'drinko_crawler', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Forbidden', 403 );
        global $wpdb;
        $id = (int) ( $_POST['id'] ?? 0 );
        $wpdb->delete( $wpdb->prefix . 'drinko_crawl_results', [ 'id' => $id ] );
        wp_send_json_success();
    }

    // ── AJAX: limpar resultados antigos ───────────────────────────────────────

    public static function ajax_clear_results(): void {
        check_ajax_referer( 'drinko_crawler', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Forbidden', 403 );
        global $wpdb;
        $wpdb->query( "DELETE FROM {$wpdb->prefix}drinko_crawl_results WHERE status IN ('ignorado','importado')" );
        wp_send_json_success( [ 'msg' => 'Resultados antigos removidos.' ] );
    }

    // ── AJAX: bulk delete ────────────────────────────────────────────────────

    public static function ajax_bulk_delete(): void {
        check_ajax_referer( 'drinko_crawler', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Forbidden', 403 );
        global $wpdb;
        $raw_ids = $_POST['ids'] ?? [];
        if ( ! is_array( $raw_ids ) ) {
            $raw_ids = array_filter( array_map( 'intval', explode( ',', (string) $raw_ids ) ) );
        }
        $ids = array_map( 'intval', $raw_ids );
        if ( empty( $ids ) ) { wp_send_json_error( 'Nenhum ID recebido.' ); return; }
        $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
        $deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}drinko_crawl_results WHERE id IN ($placeholders)", ...$ids ) );
        wp_send_json_success( [ 'deleted' => (int) $deleted ] );
    }

    // ── AJAX: bulk import (importa um item por vez via fila no JS) ────────────

    public static function ajax_bulk_import(): void {
        check_ajax_referer( 'drinko_crawler', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Forbidden', 403 );
        $id  = (int) ( $_POST['id'] ?? 0 );
        if ( ! $id ) { wp_send_json_error( 'ID inválido.' ); return; }
        $res = Drinko_Importer::importa_produto( $id );
        $res['ok'] ? wp_send_json_success( $res ) : wp_send_json_error( $res['msg'] );
    }

    // ── Página Importar Feed AWIN ─────────────────────────────────────────────

    public static function page_feed(): void {
        $resultado = null;
        if (
            isset( $_POST['drinko_feed_nonce'] ) &&
            wp_verify_nonce( $_POST['drinko_feed_nonce'], 'drinko_feed_upload' ) &&
            current_user_can( 'manage_options' )
        ) {
            $loja_key = sanitize_key( $_POST['feed_loja'] ?? '' );
            if ( ! empty( $_FILES['feed_csv']['tmp_name'] ) ) {
                $tmp      = $_FILES['feed_csv']['tmp_name'];
                $filename = strtolower( $_FILES['feed_csv']['name'] );
                $conteudo = str_ends_with( $filename, '.gz' ) || mime_content_type( $tmp ) === 'application/gzip'
                    ? @file_get_contents( 'compress.zlib://' . $tmp )
                    : @file_get_contents( $tmp );
                $resultado = $conteudo
                    ? Drinko_Feed_Importer::processar( $conteudo, $loja_key )
                    : [ 'erro' => 'Não foi possível ler o arquivo.' ];
            } else {
                $resultado = [ 'erro' => 'Nenhum arquivo enviado.' ];
            }
        }

        $lojas = Drinko_Stores::all();
        ?>
        <div class="wrap drinko-wrap">
        <h1>&#128451; Importar Feed AWIN</h1>
        <?php if ( $resultado ) : ?>
            <?php if ( isset( $resultado['erro'] ) ) : ?>
                <div class="notice notice-error"><p>&#10007; <?= esc_html( $resultado['erro'] ) ?></p></div>
            <?php else : ?>
                <div class="notice notice-success is-dismissible"><p>
                    &#10003; Feed processado: <strong><?= (int) $resultado['linhas'] ?></strong> linhas &nbsp;|&nbsp;
                    <strong style="color:#2e7d32"><?= (int) $resultado['novos'] ?></strong> novos &nbsp;|&nbsp;
                    <strong style="color:#e65100"><?= (int) $resultado['precos'] ?></strong> preço atualizado &nbsp;|&nbsp;
                    <strong style="color:#999"><?= (int) $resultado['ignorados'] ?></strong> sem mudança &nbsp;|&nbsp;
                    <strong style="color:#c62828"><?= (int) $resultado['erros'] ?></strong> erros
                </p>
                <?php if ( $resultado['novos'] > 0 || $resultado['precos'] > 0 ) : ?>
                    <p><a href="<?= esc_url( admin_url( 'admin.php?page=drinko-crawler-results' ) ) ?>" class="button button-primary">Ver resultados →</a></p>
                <?php endif; ?>
                </div>
            <?php endif; ?>
        <?php endif; ?>
        <div class="drinko-panel" style="max-width:640px;margin-top:24px;padding:24px">
            <form method="post" enctype="multipart/form-data">
                <?php wp_nonce_field( 'drinko_feed_upload', 'drinko_feed_nonce' ); ?>
                <table class="form-table"><tbody>
                    <tr><th scope="row" style="width:140px">Loja</th><td>
                        <select name="feed_loja" style="min-width:200px">
                            <?php foreach ( $lojas as $key => $cfg ) : ?>
                                <option value="<?= esc_attr( $key ) ?>"><?= esc_html( $cfg['label'] ) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </td></tr>
                    <tr><th scope="row">Arquivo CSV</th><td>
                        <input type="file" name="feed_csv" accept=".csv,.gz,.csv.gz">
                        <p class="description">Aceita <code>.csv</code> ou <code>.csv.gz</code>.</p>
                    </td></tr>
                </tbody></table>
                <p style="margin-top:16px"><button type="submit" class="button button-primary button-large">&#8593; Processar feed</button></p>
            </form>
        </div>
        </div>
        <?php
    }
}
