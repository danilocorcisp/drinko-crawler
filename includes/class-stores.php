<?php
defined( 'ABSPATH' ) || exit;

/**
 * Drinko Crawler — Lojas e Redes de Afiliação
 *
 * PHP 8.0+ (servidor: 8.3)
 *
 * Versão 1.1.0 — URLs e parsers atualizados:
 *   Wine  → /vinhos/tinto/cVINHOS-atTIPO_TINTO.html?pagina=N  (ld+json SSR)
 *   Evino → /vinhos/tinto                                      (dataLayer SSR)
 */
class Drinko_Stores {

    // ── Affid global ──────────────────────────────────────────────────────

    public static function get_affid(): string {
        return (string) get_option( 'drinko_affid', 'YOUR_AWIN_AFFID' );
    }

    // ── Redes de afiliação ────────────────────────────────────────────────
    // Placeholders: {MID}, {AFFID}, {URL}, {CLICKREF}

    public static function get_networks(): array {
        $saved = get_option( 'drinko_networks', [] );
        if ( ! empty( $saved ) ) return $saved;

        return [
            'awin' => [
                'label'        => 'AWIN',
                'url_template' => 'https://www.awin1.com/cread.php?awinmid={MID}&awinaffid={AFFID}&clickref={CLICKREF}&ued={URL}',
            ],
            'zanox' => [
                'label'        => 'Zanox / AWIN Legacy',
                'url_template' => 'https://ad.zanox.com/ppc/?{MID}&ULPe=[[{URL}]]',
            ],
            'cj' => [
                'label'        => 'CJ Affiliate',
                'url_template' => 'https://www.anrdoezrs.net/click-{AFFID}-{MID}?url={URL}',
            ],
            'admitad' => [
                'label'        => 'Admitad',
                'url_template' => 'https://example-network.com/g/{AFFID}/{MID}/?ulp={URL}',
            ],
            'lomadee' => [
                'label'        => 'Lomadee',
                'url_template' => 'https://developer.lomadee.com/redir/validation/?sourceId={AFFID}&url={URL}',
            ],
            'direto' => [
                'label'        => 'Link direto (sem rede)',
                'url_template' => '{URL}',
            ],
        ];
    }

    // ── Monta URL de saída ────────────────────────────────────────────────

    public static function build_deeplink( string $store_url, string $network, string $mid, string $clickref = 'drinko' ): string {
        $networks = self::get_networks();
        $affid    = self::get_affid();
        $template = $networks[ $network ]['url_template'] ?? '{URL}';

        return str_replace(
            [ '{MID}', '{AFFID}', '{URL}', '{CLICKREF}' ],
            [ $mid, $affid, rawurlencode( $store_url ), $clickref ],
            $template
        );
    }

    // ── Lojas (raw, sem deeplink gerado) ──────────────────────────────────

    private static function get_stores_raw(): array {
        $saved = get_option( 'drinko_stores_raw', [] );
        if ( ! empty( $saved ) ) return $saved;

        return [

            // ----------------------------------------------------------------
            // WINE
            // Estrutura: SSR com <script type="application/ld+json"> por produto
            // Paginação: ?pagina=2, ?pagina=3 ...
            // 12 produtos por página, ~640 produtos totais
            // ----------------------------------------------------------------
            'wine' => [
                'label'       => 'Wine',
                'base_url'    => 'https://www.wine.com.br',
                'network'     => 'awin',
                'mid'         => '17770',
                'clickref'    => 'drinko',
                'parser'      => 'ldjson',
                'categorias'  => [
                    'Vinhos > Vinhos Tintos'    => '/vinhos/tinto/cVINHOS-atTIPO_TINTO.html',
                    'Vinhos > Vinhos Brancos'   => '/vinhos/branco/cVINHOS-atTIPO_BRANCO.html',
                    'Vinhos > Espumantes'       => '/vinhos/espumante/cVINHOS-atTIPO_ESPUMANTE.html',
                    'Vinhos > Vinhos Rosés'     => '/vinhos/rose/cVINHOS-atTIPO_ROSE.html',
                ],
                // Paginação: /vinhos/tinto/cVINHOS-atTIPO_TINTO.html → -p2.html, -p3.html ...
                'paginacao'   => 'suffix_html',
                'param_page'  => '',
                'img_auto'    => true,
                'img_pattern' => '',
            ],

            // ----------------------------------------------------------------
            // EVINO
            // Estrutura: SSR com window.dataLayer embutido no HTML
            //   - 51 produtos por página
            //   - Imagem: img.evino.com.br/.../products/{SKU}-standing-front.jpg
            // Paginação: ?page=2, ?page=3 ...
            // ----------------------------------------------------------------
            'evino' => [
                'label'       => 'Evino',
                'base_url'    => 'https://www.evino.com.br',
                'network'     => 'awin',
                'mid'         => '17818',
                'clickref'    => 'drinko',
                'parser'      => 'datalayer', // estratégia do parser
                'categorias'  => [
                    'Vinhos > Vinhos Tintos'    => '/vinhos/tinto',
                    'Vinhos > Vinhos Brancos'   => '/vinhos/branco',
                    'Vinhos > Espumantes'       => '/vinhos/espumante',
                    'Vinhos > Vinhos Rosés'     => '/vinhos/rose',
                    'Vinhos > Vinhos Licorosos' => '/vinhos/licoroso',
                    'Vinhos > Kit Vinhos'       => '/kits',
                ],
                'paginacao'   => 'query',
                'param_page'  => 'page',
                'img_auto'    => true,
                // padrão novo do CDN da Evino
                'img_pattern' => 'https://img.evino.com.br/evino/image/upload/t_bottle_mid,f_auto/v1/products/{ID}-standing-front.jpg',
            ],

            // ----------------------------------------------------------------
            // CARREFOUR — desativado por ora (SPA headless, precisa API VTEX)
            // ----------------------------------------------------------------
            'carrefour' => [
                'label'       => 'Carrefour',
                'base_url'    => 'https://mercado.carrefour.com.br',
                'network'     => 'awin',
                'mid'         => '17665',
                'clickref'    => 'drinko',
                'parser'      => 'vtex',
                'categorias'  => [],  // vazio = desativado na UI
                'paginacao'   => 'query',
                'param_page'  => 'page',
                'img_auto'    => true,
                'img_pattern' => '',
            ],

            // ----------------------------------------------------------------
            // DECANTER
            // ----------------------------------------------------------------
            'decanter' => [
                'label'       => 'Decanter',
                'base_url'    => 'https://www.decanter.com.br',
                'network'     => 'awin',
                'mid'         => '50557',
                'clickref'    => 'drinko',
                'parser'      => 'generico',
                'categorias'  => [
                    'Vinhos > Vinhos Tintos'  => '/vinho-tinto',
                    'Vinhos > Vinhos Brancos' => '/vinho-branco',
                    'Vinhos > Espumantes'     => '/espumante',
                    'Vinhos > Vinhos Rosés'   => '/vinho-rose',
                ],
                'paginacao'   => 'query',
                'param_page'  => 'page',
                'img_auto'    => false,
                'img_pattern' => '',
            ],

            // ----------------------------------------------------------------
            // DESCORCHA (Shopify)
            // Endpoint JSON: /collections/{handle}/products.json?limit=250&page=N
            // Tags do produto contêm país, uva, região
            // ----------------------------------------------------------------
            'descorcha' => [
                'label'       => 'Descorcha',
                'base_url'    => 'https://br.descorcha.com',
                'network'     => 'awin',
                'mid'         => '114398',
                'clickref'    => 'drinko',
                'parser'      => 'shopify_json',
                'categorias'  => [
                    'Vinhos > Vinhos Tintos'    => '/collections/vinhos-tintos/products.json',
                    'Vinhos > Vinhos Brancos'   => '/collections/vinhos-brancos/products.json',
                    'Vinhos > Vinhos Rosés'     => '/collections/vinhos-rose/products.json',
                    'Vinhos > Espumantes'       => '/collections/espumantes/products.json',
                ],
                'paginacao'   => 'shopify_json',
                'param_page'  => 'page',
                'img_auto'    => false,
                'img_pattern' => '',
            ],

        ];
    }

    // ── all() — interface pública ──────────────────────────────────────────

    public static function all(): array {
        $raw = self::get_stores_raw();
        $out = [];

        foreach ( $raw as $slug => $cfg ) {
            $cfg['deeplink'] = self::deeplink_prefix(
                $cfg['network'],
                $cfg['mid'],
                $cfg['clickref'] ?? 'drinko'
            );
            $out[ $slug ] = $cfg;
        }

        return $out;
    }

    private static function deeplink_prefix( string $network, string $mid, string $clickref ): string {
        $networks = self::get_networks();
        $affid    = self::get_affid();
        $template = $networks[ $network ]['url_template'] ?? '{URL}';

        $parts  = explode( '{URL}', $template, 2 );
        $prefix = str_replace(
            [ '{MID}', '{AFFID}', '{CLICKREF}' ],
            [ $mid, $affid, $clickref ],
            $parts[0]
        );

        return $prefix;
    }

    // ── Compatibilidade com chamadas existentes ───────────────────────────

    public static function get( string $key ): ?array {
        return self::all()[ $key ] ?? null;
    }

    public static function deeplink( string $loja_key, string $product_url ): string {
        $cfg = self::get( $loja_key );
        if ( ! $cfg ) return $product_url;
        return $cfg['deeplink'] . rawurlencode( $product_url );
    }

    public static function deeplink_from_cfg( array $cfg, string $product_url ): string {
        return self::build_deeplink(
            $product_url,
            $cfg['network']  ?? 'direto',
            $cfg['mid']      ?? '',
            $cfg['clickref'] ?? 'drinko'
        );
    }

    public static function evino_image_url( string $id ): string {
        return "https://img.evino.com.br/evino/image/upload/t_bottle_mid,f_auto/v1/products/{$id}-standing-front.jpg";
    }

    public static function categoria_feedao( string $tax_cat ): array {
        if ( str_starts_with( $tax_cat, 'Vinhos' ) )         return [ 'Vinhos', $tax_cat ];
        if ( str_starts_with( $tax_cat, 'Outras Bebidas' ) ) return [ 'Outras Bebidas', $tax_cat ];
        return [ 'Vinhos', $tax_cat ];
    }

    public static function build_page_url( string $base_url, int $page, array $cfg ): string {
        // Shopify JSON: sempre inclui limit=250, página via &page=N
        if ( ( $cfg['paginacao'] ?? '' ) === 'shopify_json' ) {
            $sep = str_contains( $base_url, '?' ) ? '&' : '?';
            $url = $base_url . $sep . 'limit=250';
            if ( $page > 1 ) $url .= '&page=' . $page;
            return $url;
        }
        if ( $page <= 1 ) return $base_url;
        $tipo  = $cfg['paginacao']  ?? 'query';
        $param = $cfg['param_page'] ?? 'page';
        // Wine: /vinhos/tinto/cVINHOS.html → -p2.html, -p3.html ...
        if ( $tipo === 'suffix_html' ) {
            return preg_replace( '#\.html$#i', "-p{$page}.html", $base_url );
        }

        if ( $tipo === 'path' ) {
            return rtrim( $base_url, '/' ) . '/page/' . $page . '/';
        }
        $sep = str_contains( $base_url, '?' ) ? '&' : '?';
        return $base_url . $sep . $param . '=' . $page;
    }

    public static function get_stores_raw_public(): array {
        return self::get_stores_raw();
    }
}