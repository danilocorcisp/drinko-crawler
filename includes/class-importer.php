<?php
defined( 'ABSPATH' ) || exit;

/**
 * Drinko Crawler — Importer v1.4.0
 *
 * Mudanças v1.2.0:
 *   - importa_produto: busca regular_price real na página da loja (Wine/Evino)
 *     via Drinko_Fetcher::get() + regex no script inline do dataLayer
 *   - importa_produto: define atributo pa_store automaticamente
 *   - importa_produto: limpa OPcache após importar (evita cache stale)
 */
class Drinko_Importer {

    // ── Tabela de resultados ──────────────────────────────────────────────

    public static function create_table(): void {
        global $wpdb;
        $table   = $wpdb->prefix . 'drinko_crawl_results';
        $charset = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE IF NOT EXISTS {$table} (
            id                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            crawled_at           DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
            loja                 VARCHAR(50)     NOT NULL,
            status               VARCHAR(20)     NOT NULL DEFAULT 'pending',
            id_shop              VARCHAR(50)     NOT NULL,
            id_composto          VARCHAR(100)    NOT NULL,
            post_title           TEXT,
            category             VARCHAR(100),
            tax_product_cat      VARCHAR(150),
            sale_price           VARCHAR(20),
            regular_price        VARCHAR(20),
            sale_price_anterior  VARCHAR(20),
            url_shop             TEXT,
            product_url          TEXT,
            images               TEXT,
            images_origem        TEXT,
            post_content         TEXT,
            description_shop     TEXT,
            pa_country           VARCHAR(100),
            pa_region            VARCHAR(100),
            pa_grapes            VARCHAR(200),
            pa_winery            VARCHAR(150),
            ano                  VARCHAR(10),
            volume               VARCHAR(30),
            alcohol              VARCHAR(20),
            wine_style           VARCHAR(100),
            tax_product_tag      TEXT,
            wp_post_id           BIGINT UNSIGNED DEFAULT NULL,
            PRIMARY KEY (id),
            KEY loja_status (loja, status),
            KEY id_shop (id_shop)
        ) {$charset};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql );

        // Garante colunas que podem não existir em tabelas criadas antes da v1.3
        self::maybe_upgrade( $table );
    }

    private static function maybe_upgrade( string $table ): void {
        global $wpdb;
        $existing = $wpdb->get_col( "DESCRIBE {$table}", 0 );
        $add = [];
        if ( ! in_array( 'pa_country',    $existing, true ) ) $add[] = 'ADD COLUMN pa_country    VARCHAR(100)';
        if ( ! in_array( 'pa_region',     $existing, true ) ) $add[] = 'ADD COLUMN pa_region     VARCHAR(100)';
        if ( ! in_array( 'pa_grapes',     $existing, true ) ) $add[] = 'ADD COLUMN pa_grapes     VARCHAR(200)';
        if ( ! in_array( 'pa_winery',     $existing, true ) ) $add[] = 'ADD COLUMN pa_winery     VARCHAR(150)';
        if ( ! in_array( 'regular_price', $existing, true ) ) $add[] = 'ADD COLUMN regular_price VARCHAR(20)';
        if ( ! in_array( 'wine_style',    $existing, true ) ) $add[] = 'ADD COLUMN wine_style    VARCHAR(100)';
        if ( $add ) {
            $wpdb->query( "ALTER TABLE {$table} " . implode( ', ', $add ) );
        }
    }

    // ── Salva resultado do crawl ──────────────────────────────────────────

    public static function salva_resultado( array $row, string $loja ): string {
        global $wpdb;
        $table = $wpdb->prefix . 'drinko_crawl_results';

        $id_shop    = (string) ( $row['ID-Shop'] ?? '' );
        $preco_novo = trim( $row['sale_price'] ?? '' );

        [ $status, $post_id ] = self::detecta_status( $id_shop, $row );

        $preco_anterior = '';

        if ( $status === 'preco_mudou' && $post_id ) {
            $preco_anterior = (string) (
                get_post_meta( $post_id, '_sale_price', true )
                ?: get_post_meta( $post_id, '_price', true )
            );

            self::aplica_atualizacao_preco( $post_id, $row );
            self::garante_metas_rastreamento( $post_id, $id_shop, $row );

            $status = 'preco_atualizado';
        }

        $wpdb->insert( $table, [
            'loja'                => $loja,
            'status'              => $status,
            'id_shop'             => $id_shop,
            'id_composto'         => $row['Unnamed: 0']      ?? '',
            'post_title'          => $row['post_title']      ?? '',
            'category'            => $row['Category']        ?? '',
            'tax_product_cat'     => $row['tax:product_cat'] ?? '',
            'sale_price'          => $preco_novo,
            'regular_price'       => $row['regular_price']   ?? '',
            'sale_price_anterior' => $preco_anterior,
            'url_shop'            => $row['URLShop']         ?? '',
            'product_url'         => $row['product_url']     ?? '',
            'images'              => $row['images']          ?? '',
            'images_origem'       => $row['images_origem']   ?? '',
            'post_content'        => $row['post_content']    ?? '',
            'description_shop'    => mb_substr( $row['DescriptionShop'] ?? '', 0, 800 ),
            'pa_country'          => $row['attribute:pa_country'] ?? '',
            'pa_region'           => $row['attribute:pa_region']  ?? '',
            'pa_grapes'           => $row['attribute:pa_grapes']  ?? '',
            'pa_winery'           => $row['attribute:pa_winery']  ?? '',
            'ano'                 => $row['Ano']             ?? '',
            'volume'              => $row['Volume']          ?? '',
            'alcohol'             => $row['AlcoholContent']  ?? '',
            'wine_style'          => $row['WineStyle(Classificacao)'] ?? '',
            'tax_product_tag'     => $row['tax:product_tag'] ?? '',
            'wp_post_id'          => $post_id ?: null,
        ] );

        if ( ! $wpdb->insert_id ) {
            $err = $wpdb->last_error ?: 'unknown error';
            error_log( 'Drinko salva_resultado FAIL: ' . $err
                . ' | loja='    . $loja
                . ' | id_shop=' . $id_shop
                . ' | title='   . mb_substr( $row['post_title'] ?? '', 0, 60 )
                . ' | desc_len='. strlen( $row['DescriptionShop'] ?? '' )
            );
            return 'erro_insert';
        }

        return $status;
    }

    // ── Detecção de status ────────────────────────────────────────────────

    private static function detecta_status( string $id_shop, array $row ): array {
        if ( ! $id_shop ) return [ 'novo', 0 ];

        $id_composto = $row['Unnamed: 0'] ?? '';
        $titulo      = trim( $row['post_title'] ?? '' );

        $post_id = self::busca_post_por_meta( 'drinko_id_shop', $id_shop );
        if ( ! $post_id && $id_composto ) {
            $post_id = self::busca_post_por_meta( 'drinko_id_shop', $id_composto );
        }
        if ( ! $post_id && $id_composto ) {
            $post_id = self::busca_post_por_meta( '_sku', $id_composto );
        }
        if ( ! $post_id ) {
            $post_id = self::busca_post_por_meta( '_sku', $id_shop );
        }
        if ( ! $post_id && ! empty( $row['URLShop'] ) ) {
            $post_id = self::busca_post_por_meta( 'drinko_url_shop', $row['URLShop'] );
        }
        if ( ! $post_id && $titulo ) {
            $post_id = self::busca_post_por_titulo( $titulo );
        }

        if ( ! $post_id ) return [ 'novo', 0 ];

        $preco_atual = trim( (string) (
            get_post_meta( $post_id, '_sale_price', true )
            ?: get_post_meta( $post_id, '_price', true )
        ) );
        $preco_novo = trim( $row['sale_price'] ?? '' );

        if ( $preco_novo && $preco_atual !== $preco_novo ) {
            return [ 'preco_mudou', $post_id ];
        }

        return [ 'ignorado', $post_id ];
    }

    // ── Atualização automática de preço ───────────────────────────────────

    private static function aplica_atualizacao_preco( int $post_id, array $row ): void {
        $sale    = $row['sale_price']    ?? '';
        $regular = $row['regular_price'] ?? '';

        update_post_meta( $post_id, '_price',         $sale );
        update_post_meta( $post_id, '_sale_price',    $sale );
        update_post_meta( $post_id, '_regular_price', $regular ?: $sale );

        if ( function_exists( 'wc_delete_product_transients' ) ) {
            wc_delete_product_transients( $post_id );
        }

        error_log( "[Drinko Crawler] Preço atualizado: post #{$post_id} → {$sale}" );
    }

    private static function garante_metas_rastreamento( int $post_id, string $id_shop, array $row ): void {
        $id_composto = $row['Unnamed: 0'] ?? '';

        if ( ! get_post_meta( $post_id, 'drinko_id_shop', true ) && $id_shop ) {
            update_post_meta( $post_id, 'drinko_id_shop',     $id_shop );
            update_post_meta( $post_id, 'drinko_id_composto', $id_composto );
            update_post_meta( $post_id, 'drinko_store',       $row['store'] ?? '' );
            update_post_meta( $post_id, 'drinko_url_shop',    $row['URLShop'] ?? '' );
        }
        if ( ! get_post_meta( $post_id, '_sku', true ) && $id_composto ) {
            update_post_meta( $post_id, '_sku', $id_composto );
        }
    }

    // ── Busca preço original na página da loja ────────────────────────────
    // Wine:  itemObject.price = '69.90'  (1ª atribuição no script inline)
    // Evino: "recommended":6990 no var TC ou __PRELOADED_STATE__

    private static function busca_regular_price( string $url_shop, string $loja, string $sale_price ): string {
        if ( ! $url_shop ) return $sale_price;

        $html = Drinko_Fetcher::get( $url_shop, 2, 500 );
        if ( ! $html ) return $sale_price;

        if ( $loja === 'wine' ) {
            // Padrão: itemObject.price = '69.90'  seguido de nova atribuição com preço menor
            // Pega TODAS as atribuições e usa a MAIOR como preço original
            preg_match_all( '#itemObject\.price\s*=\s*["\'](\d+\.?\d*)["\']#', $html, $m );
            if ( ! empty( $m[1] ) ) {
                $precos = array_map( 'floatval', $m[1] );
                $maior  = max( $precos );
                $formatted = number_format( $maior, 2, '.', '' );
                if ( $formatted !== $sale_price ) {
                    return $formatted;
                }
            }
        }

        if ( $loja === 'evino' ) {
            // Fonte 1: var TC com prices.recommended (em centavos)
            preg_match( '#"recommended"\s*:\s*(\d+)#', $html, $m );
            if ( ! empty( $m[1] ) ) {
                $recommended = number_format( (float) $m[1] / 100, 2, '.', '' );
                if ( $recommended !== $sale_price && (float) $recommended > (float) $sale_price ) {
                    return $recommended;
                }
            }
            // Fonte 2: ld+json offers.highPrice
            preg_match( '#"highPrice"\s*:\s*"?([\d.]+)"?#', $html, $m2 );
            if ( ! empty( $m2[1] ) ) {
                $high = number_format( (float) $m2[1], 2, '.', '' );
                if ( $high !== $sale_price && (float) $high > (float) $sale_price ) {
                    return $high;
                }
            }
        }

        return $sale_price;
    }

    // ── Importa produto novo ──────────────────────────────────────────────

    public static function importa_produto( int $result_id ): array {
        global $wpdb;
        $table = $wpdb->prefix . 'drinko_crawl_results';
        $res   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $result_id ), ARRAY_A );

        if ( ! $res ) return [ 'ok' => false, 'msg' => 'Resultado não encontrado.' ];

        // Guard: nunca importar kits
        if ( stripos( $res['post_title'] ?? '', 'kit' ) !== false ) {
            global $wpdb;
            $wpdb->delete( $wpdb->prefix . 'drinko_crawl_results', [ 'id' => $result_id ] );
            return [ 'ok' => false, 'msg' => 'Kit ignorado e removido da fila.' ];
        }

        $loja      = $res['loja']       ?? '';
        $url_shop  = $res['url_shop']   ?? '';
        $sale      = $res['sale_price'] ?? '';

        // Busca preço original na página da loja (regular_price riscado)
        $regular = $res['regular_price'] ?? '';
        if ( ! $regular || $regular === $sale ) {
            $regular = self::busca_regular_price( $url_shop, $loja, $sale );
        }

        // Sideload da imagem
        $thumb_id = 0;
        $img_url  = $res['images_origem'] ?: $res['images'];
        if ( $img_url ) {
            $thumb_id = self::sideload_image( $img_url, $res['post_title'] );
        }

        // ── Descrição via Claude API (se key configurada) ──────────────
        $post_content = self::gera_descricao( $res );

        $post_id = wp_insert_post( [
            'post_type'    => 'product',
            'post_status'  => 'publish',
            'post_title'   => $res['post_title'],
            'post_content' => $post_content,
        ], true );

        if ( is_wp_error( $post_id ) ) {
            return [ 'ok' => false, 'msg' => $post_id->get_error_message() ];
        }

        $metas = [
            '_product_url'            => $res['product_url'],
            '_button_text'            => 'Ver Preço',
            '_price'                  => $sale,
            '_sale_price'             => $sale,
            '_regular_price'          => $regular,
            '_external_url'           => $res['product_url'],
            '_sku'                    => $res['id_composto'],
            'drinko_id_shop'          => $res['id_shop'],
            'drinko_id_composto'      => $res['id_composto'],
            'drinko_store'            => $loja,
            'drinko_url_shop'         => $url_shop,
            'drinko_description_shop' => $res['description_shop'],
        ];

        foreach ( $metas as $key => $val ) {
            update_post_meta( $post_id, $key, $val );
        }

        // Tipo externo
        wp_set_object_terms( $post_id, 'external', 'product_type' );

        // ── Atributos WooCommerce ─────────────────────────────────────────
        // Registra cada atributo via wp_set_object_terms + _product_attributes
        // para aparecer corretamente na ficha do produto.
        $cfg_store   = Drinko_Stores::get( $loja );
        $store_label = $cfg_store['label'] ?? ucfirst( $loja );

        $attrs_map = [
            // taxonomy    => [ valor, label para wc_create_attribute ]
            'pa_country' => [ $res['pa_country'] ?? '', 'País' ],
            'pa_region'  => [ $res['pa_region']  ?? '', 'Região' ],
            'pa_grapes'  => [ $res['pa_grapes']  ?? '', 'Uvas' ],
            'pa_winery'  => [ $res['pa_winery']  ?? '', 'Vinícola' ],
            'pa_store'   => [ $store_label,             'Loja' ],
        ];

        $product_attributes = [];
        $position = 0;

        foreach ( $attrs_map as $taxonomy => $info ) {
            [ $value, $label ] = $info;
            if ( ! $value ) continue;

            // Garante que o atributo global existe no WooCommerce
            if ( ! taxonomy_exists( $taxonomy ) ) {
                $slug = str_replace( 'pa_', '', $taxonomy );
                if ( function_exists( 'wc_create_attribute' ) ) {
                    wc_create_attribute( [
                        'name'         => $label,
                        'slug'         => $slug,
                        'type'         => 'select',
                        'order_by'     => 'menu_order',
                        'has_archives' => false,
                    ] );
                }
                delete_transient( 'wc_attribute_taxonomies' );
                if ( function_exists( 'WC_Post_types::register_taxonomies' ) || class_exists( 'WC_Post_types' ) ) {
                    WC_Post_types::register_taxonomies();
                }
            }

            if ( ! taxonomy_exists( $taxonomy ) ) continue;

            // pa_grapes pode ter múltiplos valores separados por |
            $terms = array_filter( array_map( 'trim', explode( '|', $value ) ) );
            if ( empty( $terms ) ) continue;

            wp_set_object_terms( $post_id, $terms, $taxonomy );

            // Taxonomy 'store' (ReHub) — espelho do pa_store para uso como filtro de loja
            if ( $taxonomy === 'pa_store' && taxonomy_exists( 'store' ) ) {
                wp_set_object_terms( $post_id, $terms, 'store' );
            }

            $product_attributes[ $taxonomy ] = [
                'name'         => $taxonomy,
                'value'        => '',
                'position'     => $position++,
                'is_visible'   => 1,
                'is_variation' => 0,
                'is_taxonomy'  => 1,
            ];
        }

        if ( $product_attributes ) {
            update_post_meta( $post_id, '_product_attributes', $product_attributes );
        }


        // ── Categorias ────────────────────────────────────────────────────
        // tax_product_cat pode ser "Vinhos > Vinhos Tintos" (pai > filho)
        // Vincula TODOS os níveis para que o WooCommerce exiba o breadcrumb completo.
        if ( $res['tax_product_cat'] ) {
            $term_ids    = [];
            $cat_strings = array_map( 'trim', explode( ',', $res['tax_product_cat'] ) );

            foreach ( $cat_strings as $cat_str ) {
                $parts     = array_map( 'trim', explode( '>', $cat_str ) );
                $parent_id = 0;

                // Percorre cada nível para garantir que o pai existe,
                // mas vincula APENAS a categoria mais específica (último nível).
                $last_term_id = 0;
                foreach ( $parts as $part ) {
                    if ( ! $part ) continue;
                    $term = get_term_by( 'name', $part, 'product_cat' )
                         ?: get_term_by( 'slug', sanitize_title( $part ), 'product_cat' );

                    if ( $term ) {
                        $last_term_id = (int) $term->term_id;
                        $parent_id    = (int) $term->term_id;
                    } else {
                        $new_term = wp_insert_term( $part, 'product_cat', [ 'parent' => $parent_id ] );
                        if ( ! is_wp_error( $new_term ) ) {
                            $last_term_id = (int) $new_term['term_id'];
                            $parent_id    = (int) $new_term['term_id'];
                        }
                    }
                }
                // Adiciona só o termo folha (mais específico)
                if ( $last_term_id ) $term_ids[] = $last_term_id;
            }

            if ( $term_ids ) {
                wp_set_object_terms( $post_id, array_unique( $term_ids ), 'product_cat' );
            }
        }

        // ── Tags ──────────────────────────────────────────────────────────
        // Sempre inclui a loja como tag; complementa com os outros valores do parser.
        {
            $tags_raw = array_filter( array_map( 'trim', explode( '|', $res['tax_product_tag'] ?? '' ) ) );
            // Garantir que a loja está presente mesmo se tax_product_tag vier vazio
            if ( $loja && ! in_array( $loja, $tags_raw, true ) ) {
                $cfg_store   = Drinko_Stores::get( $loja );
                $tags_raw[]  = $cfg_store['label'] ?? ucfirst( $loja );
            }
            $tags = array_values( array_unique( array_filter( $tags_raw ) ) );
            if ( $tags ) {
                wp_set_object_terms( $post_id, $tags, 'product_tag' );
            }
        }

        // Imagem
        if ( $thumb_id ) {
            set_post_thumbnail( $post_id, $thumb_id );
            $img_drinko = wp_get_attachment_url( $thumb_id );
            update_post_meta( $post_id, 'drinko_image_url', $img_drinko );
            $wpdb->update( $table, [ 'images' => $img_drinko ], [ 'id' => $result_id ] );
        }

        // Atualiza regular_price na tabela também
        $wpdb->update( $table, [
            'status'        => 'importado',
            'wp_post_id'    => $post_id,
            'regular_price' => $regular,
        ], [ 'id' => $result_id ] );

        return [ 'ok' => true, 'post_id' => $post_id, 'edit_url' => get_edit_post_link( $post_id, 'raw' ) ];
    }

    // ── Atualiza preço (ação manual via UI) ───────────────────────────────

    public static function atualiza_preco( int $result_id ): array {
        global $wpdb;
        $table = $wpdb->prefix . 'drinko_crawl_results';
        $res   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $result_id ), ARRAY_A );

        if ( ! $res ) return [ 'ok' => false, 'msg' => 'Resultado não encontrado.' ];

        $post_id = self::busca_post_por_meta( 'drinko_id_shop', $res['id_shop'] );
        if ( ! $post_id ) $post_id = self::busca_post_por_meta( '_sku', $res['id_composto'] );
        if ( ! $post_id ) $post_id = self::busca_post_por_meta( 'drinko_url_shop', $res['url_shop'] );
        if ( ! $post_id ) $post_id = self::busca_post_por_titulo( $res['post_title'] );

        if ( ! $post_id ) return [ 'ok' => false, 'msg' => 'Post não encontrado no WP.' ];

        // Busca preço original atualizado
        $sale    = $res['sale_price'] ?? '';
        $regular = $res['regular_price'] ?? '';
        if ( ! $regular || $regular === $sale ) {
            $regular = self::busca_regular_price( $res['url_shop'] ?? '', $res['loja'] ?? '', $sale );
        }

        self::aplica_atualizacao_preco( $post_id, [
            'sale_price'    => $sale,
            'regular_price' => $regular,
        ] );
        self::garante_metas_rastreamento( $post_id, $res['id_shop'], [
            'Unnamed: 0' => $res['id_composto'],
            'store'      => $res['loja'],
            'URLShop'    => $res['url_shop'],
        ] );

        $wpdb->update( $table, [
            'status'        => 'preco_atualizado',
            'wp_post_id'    => $post_id,
            'regular_price' => $regular,
        ], [ 'id' => $result_id ] );

        return [ 'ok' => true, 'post_id' => $post_id ];
    }

    // ── Helpers de busca ─────────────────────────────────────────────────

    private static function busca_post_por_meta( string $meta_key, string $meta_value ): int {
        if ( ! $meta_value ) return 0;
        $posts = get_posts( [
            'post_type'   => 'any',
            'post_status' => [ 'publish', 'draft', 'pending', 'private' ],
            'meta_query'  => [ [ 'key' => $meta_key, 'value' => $meta_value, 'compare' => '=' ] ],
            'numberposts' => 1,
            'fields'      => 'ids',
        ] );
        return ! empty( $posts ) ? (int) $posts[0] : 0;
    }

    private static function busca_post_por_titulo( string $titulo ): int {
        global $wpdb;
        $post_id = $wpdb->get_var( $wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts}
             WHERE post_title = %s
               AND post_type = 'product'
               AND post_status IN ('publish','draft','pending','private')
             ORDER BY ID ASC
             LIMIT 1",
            $titulo
        ) );
        return $post_id ? (int) $post_id : 0;
    }

    // ── Sideload de imagem ────────────────────────────────────────────────

    // ── Descrição via Claude API ou fórmula padrão ───────────────────────────

    private static function gera_descricao( array $res ): string {
        $api_key     = get_option( 'drinko_anthropic_key', '' );
        $desc_shop   = trim( $res['description_shop'] ?? '' );
        $titulo      = $res['post_title'] ?? '';
        $pais        = $res['pa_country'] ?? '';
        $uvas        = str_replace( '|', ' e ', $res['pa_grapes'] ?? '' );
        $regiao      = $res['pa_region']  ?? '';
        $winery      = $res['pa_winery']  ?? '';
        $cat         = $res['tax_product_cat'] ?? '';

        // Fórmula padrão (fallback sem API ou sem descrição da loja)
        $tipo = 'vinho';
        if ( stripos( $cat, 'espumante' ) !== false ) $tipo = 'espumante';
        elseif ( stripos( $cat, 'licoroso' ) !== false ) $tipo = 'vinho licoroso';
        elseif ( stripos( $cat, 'rosé' ) !== false || stripos( $cat, 'rose' ) !== false ) $tipo = 'vinho rosé';
        elseif ( stripos( $cat, 'branco' ) !== false ) $tipo = 'vinho branco';

        $partes = [ "O {$titulo} é um {$tipo}" ];
        if ( $pais )   $partes[] = "produzido em {$pais}";
        if ( $uvas )   $partes[] = "com as uvas {$uvas}";
        if ( $regiao ) $partes[] = "na região de {$regiao}";
        if ( $winery ) $partes[] = "pela vinícola {$winery}";
        $formula = rtrim( implode( ', ', $partes ), ',' ) . '.';

        if ( ! $api_key || ! $desc_shop ) return $formula;

        // Prompt para o Claude
        $prompt = "Reescreva a descrição abaixo para um blog editorial brasileiro de vinhos. "
                . "Regras: português do Brasil, tom elegante e informativo, 2 a 3 frases curtas, "
                . "sem mencionar preço, sem mencionar nome de loja, sem frases genéricas como "
                . "'possui características únicas'. Retorne apenas o texto, sem aspas, sem explicações.\n\n"
                . "Vinho: {$titulo}\n"
                . "Descrição original: {$desc_shop}";

        $response = wp_remote_post( 'https://api.anthropic.com/v1/messages', [
            'timeout' => 20,
            'headers' => [
                'x-api-key'         => $api_key,
                'anthropic-version' => '2023-06-01',
                'content-type'      => 'application/json',
            ],
            'body' => wp_json_encode( [
                'model'      => 'claude-haiku-4-5-20251001',
                'max_tokens' => 300,
                'messages'   => [
                    [ 'role' => 'user', 'content' => $prompt ],
                ],
            ] ),
        ] );

        if ( is_wp_error( $response ) ) return $formula;

        $body = json_decode( wp_remote_retrieve_body( $response ), true );
        $text = trim( $body['content'][0]['text'] ?? '' );

        return $text ?: $formula;
    }

    public static function sideload_image( string $url, string $title = '' ): int {
        if ( ! $url ) return 0;
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $head = wp_remote_head( $url, [ 'timeout' => 10, 'sslverify' => false ] );
        if ( is_wp_error( $head ) || wp_remote_retrieve_response_code( $head ) !== 200 ) {
            error_log( "[Drinko Crawler] Imagem não encontrada: {$url}" );
            return 0;
        }

        $tmp = download_url( $url );
        if ( is_wp_error( $tmp ) ) {
            error_log( "[Drinko Crawler] Falha ao baixar imagem: " . $tmp->get_error_message() );
            return 0;
        }

        $ext      = pathinfo( parse_url( $url, PHP_URL_PATH ), PATHINFO_EXTENSION ) ?: 'jpg';
        $filename = sanitize_file_name( ( $title ?: 'produto' ) . '.' . $ext );
        $file     = [
            'name'     => $filename,
            'type'     => wp_check_filetype( $filename )['type'] ?: 'image/jpeg',
            'tmp_name' => $tmp,
            'error'    => 0,
            'size'     => filesize( $tmp ),
        ];

        $att_id = media_handle_sideload( $file, 0, $title );
        @unlink( $tmp );

        if ( is_wp_error( $att_id ) ) {
            error_log( "[Drinko Crawler] Sideload falhou: " . $att_id->get_error_message() );
            return 0;
        }
        return (int) $att_id;
    }

    // ── Contagens e busca para a UI ───────────────────────────────────────

    public static function contagens(): array {
        global $wpdb;
        $table = $wpdb->prefix . 'drinko_crawl_results';
        $rows  = $wpdb->get_results(
            "SELECT status, COUNT(*) as total FROM {$table} GROUP BY status",
            ARRAY_A
        );
        $out = [];
        foreach ( $rows as $r ) {
            $out[ $r['status'] ] = (int) $r['total'];
        }
        return $out;
    }

    public static function busca( string $status = '', string $loja = '', int $limit = 50, int $offset = 0 ): array {
        global $wpdb;
        $table  = $wpdb->prefix . 'drinko_crawl_results';
        $where  = [];
        $params = [];

        if ( $status ) { $where[] = 'status = %s'; $params[] = $status; }
        if ( $loja   ) { $where[] = 'loja   = %s'; $params[] = $loja;   }

        $where_sql = $where ? 'WHERE ' . implode( ' AND ', $where ) : '';
        $params[]  = $limit;
        $params[]  = $offset;

        return $wpdb->get_results(
            $wpdb->prepare( "SELECT * FROM {$table} {$where_sql} ORDER BY crawled_at DESC LIMIT %d OFFSET %d", ...$params ),
            ARRAY_A
        );
    }
}
