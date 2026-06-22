<?php
defined( 'ABSPATH' ) || exit;

/**
 * Drinko Feed Importer — processa CSV de feed AWIN
 * e alimenta a tabela drinko_crawl_results via Drinko_Importer::salva_resultado()
 */
class Drinko_Feed_Importer {

    private static array $col_map = [
        'aw_deep_link'        => 'product_url',
        'product_name'        => 'post_title',
        'merchant_product_id' => 'ID-Shop',
        'aw_product_id'       => 'aw_product_id',
        'aw_thumb_url'        => 'images_thumb',
        'merchant_thumb_url'  => 'images_thumb2',
        'alternate_image'     => 'images_alt1',
        'alternate_image_two' => 'images_alt2',
        'large_image'         => 'images',
        'merchant_image_url'  => 'images_fallback',
        'aw_image_url'        => 'images_fallback2',
        'description'         => 'DescriptionShop',
        'merchant_category'   => 'merchant_category',
        'search_price'        => 'sale_price',
        'store_price'         => 'regular_price',
        'merchant_deep_link'  => 'URLShop',
        'merchant_name'       => 'store_label',
        'merchant_id'         => 'merchant_id',
        'brand_name'          => 'attribute:pa_winery',
        'colour'              => 'attribute:pa_colour',
        'promotional_text'    => 'promotional_text',
        'saving'              => 'saving',
        'product_price_old'   => 'product_price_old',
        'category_name'       => 'category_name',
    ];

    private static function map_categoria( string $merchant_cat ): array {
        $cat = strtolower( $merchant_cat );
        if ( str_contains( $cat, 'espumante' ) || str_contains( $cat, 'champagne' ) || str_contains( $cat, 'prosecco' ) || str_contains( $cat, 'cava' ) || str_contains( $cat, 'sparkling' ) ) {
            return [ 'Vinhos', 'Vinhos > Espumantes' ];
        }
        if ( str_contains( $cat, 'ros' ) ) {
            return [ 'Vinhos', 'Vinhos > Vinhos Rosés' ];
        }
        if ( str_contains( $cat, 'branco' ) || str_contains( $cat, 'white' ) ) {
            return [ 'Vinhos', 'Vinhos > Vinhos Brancos' ];
        }
        if ( str_contains( $cat, 'licoroso' ) || str_contains( $cat, 'porto' ) || str_contains( $cat, 'port' ) || str_contains( $cat, 'fortif' ) ) {
            return [ 'Vinhos', 'Vinhos > Vinhos Licorosos' ];
        }
        if ( str_contains( $cat, 'kit' ) || str_contains( $cat, 'combo' ) || str_contains( $cat, 'cesta' ) ) {
            return [ 'Vinhos', 'Vinhos > Kit Vinhos' ];
        }
        if ( str_contains( $cat, 'whisky' ) || str_contains( $cat, 'whiskey' ) ) {
            return [ 'Outras Bebidas', 'Outras Bebidas > Whisky' ];
        }
        if ( str_contains( $cat, 'gin' ) ) {
            return [ 'Outras Bebidas', 'Outras Bebidas > Gin' ];
        }
        if ( str_contains( $cat, 'vodka' ) ) {
            return [ 'Outras Bebidas', 'Outras Bebidas > Vodka' ];
        }
        if ( str_contains( $cat, 'cerv' ) || str_contains( $cat, 'beer' ) ) {
            return [ 'Outras Bebidas', 'Outras Bebidas > Cervejas' ];
        }
        return [ 'Vinhos', 'Vinhos > Vinhos Tintos' ];
    }

    /**
     * Limpa preço para float string: "R$ 1.299,90" → "1299.90", "305,65" → "305.65"
     */
    private static function limpa_preco( string $txt ): string {
        // Remove R$, espaços, &nbsp;
        $txt = trim( preg_replace( '/[R$\s\xc2\xa0]/u', '', $txt ) );

        if ( $txt === '' ) return '';

        // Formato com separador de milhar e vírgula decimal: 1.299,90 → 1299.90
        if ( preg_match( '/^(\d{1,3}(?:\.\d{3})+),(\d{1,2})$/', $txt, $m ) ) {
            return str_replace( '.', '', $m[1] ) . '.' . $m[2];
        }

        // Formato simples com vírgula decimal: 305,65 → 305.65
        if ( preg_match( '/^(\d+),(\d{1,2})$/', $txt, $m ) ) {
            return $m[1] . '.' . $m[2];
        }

        // Já está com ponto decimal: 305.65
        if ( preg_match( '/^\d+\.\d+$/', $txt ) ) {
            return $txt;
        }

        // Número inteiro: 305
        if ( preg_match( '/^\d+$/', $txt ) ) {
            return $txt . '.00';
        }

        return '';
    }

    private static function detecta_delimitador( string $linha ): string {
        $virgulas  = substr_count( $linha, ',' );
        $pontinhos = substr_count( $linha, ';' );
        return $pontinhos > $virgulas ? ';' : ',';
    }

    /**
     * Processa o conteúdo do CSV e salva na tabela de resultados.
     */
    public static function processar( string $csv_content, string $loja_key ): array {
        $cfg = Drinko_Stores::get( $loja_key );
        if ( ! $cfg ) {
            return [ 'erro' => "Loja '{$loja_key}' não encontrada." ];
        }

        // Remove BOM UTF-8
        $csv_content = ltrim( $csv_content, "\xEF\xBB\xBF" );
        $linhas      = explode( "\n", str_replace( [ "\r\n", "\r" ], "\n", $csv_content ) );
        $linhas      = array_values( array_filter( $linhas, 'strlen' ) );

        if ( empty( $linhas ) ) {
            return [ 'erro' => 'Arquivo CSV vazio.' ];
        }

        $delim   = self::detecta_delimitador( $linhas[0] );
        $headers = array_map( 'strtolower', array_map( 'trim', str_getcsv( $linhas[0], $delim ) ) );

        if ( empty( $headers ) ) {
            return [ 'erro' => 'Não foi possível detectar os cabeçalhos do CSV.' ];
        }

        $novos     = 0;
        $precos    = 0;
        $ignorados = 0;
        $erros     = 0;
        $linhas_ok = 0;

        for ( $i = 1; $i < count( $linhas ); $i++ ) {
            $linha = trim( $linhas[ $i ] );
            if ( ! $linha ) continue;

            $valores = str_getcsv( $linha, $delim );

            // Ajusta se a linha tiver mais ou menos colunas
            if ( count( $valores ) < count( $headers ) ) {
                $valores = array_pad( $valores, count( $headers ), '' );
            } elseif ( count( $valores ) > count( $headers ) ) {
                $valores = array_slice( $valores, 0, count( $headers ) );
            }

            $raw = array_combine( $headers, $valores );
            if ( ! $raw ) { $erros++; continue; }

            $row = self::raw_to_row( $raw, $cfg, $loja_key );

            if ( empty( $row['post_title'] ) || empty( $row['ID-Shop'] ) ) {
                $erros++;
                continue;
            }

            Drinko_Importer::salva_resultado( $row, $loja_key );

            $status = $row['_status'] ?? 'ignorado';
            if ( $status === 'novo' )            $novos++;
            elseif ( $status === 'preco_mudou' ) $precos++;
            else                                  $ignorados++;

            $linhas_ok++;
        }

        return [
            'novos'     => $novos,
            'precos'    => $precos,
            'ignorados' => $ignorados,
            'erros'     => $erros,
            'linhas'    => $linhas_ok,
        ];
    }

    private static function raw_to_row( array $raw, array $cfg, string $loja_key ): array {
        $d = [];
        foreach ( self::$col_map as $csv_col => $campo ) {
            $d[ $campo ] = $raw[ $csv_col ] ?? '';
        }

        // Imagem: prefere large_image
        $imagem = $d['images'] ?: $d['images_fallback'] ?: ( $d['images_fallback2'] ?? '' ) ?: ( $d['images_thumb'] ?? '' ) ?: ( $d['images_thumb2'] ?? '' );

        // Preços
        $sale    = self::limpa_preco( $d['sale_price'] );
        $regular = self::limpa_preco( $d['regular_price'] );
        if ( ! $regular || (float) $regular < (float) $sale ) {
            $regular = $sale;
        }

        // Categoria
        [$category, $tax_cat] = self::map_categoria( $d['merchant_category'] );

        $id_shop     = trim( $d['ID-Shop'] );
        $store       = $cfg['label'];
        $id_composto = $store . '-' . $id_shop;

        // aw_deep_link já tem o affid embutido — usa direto como product_url
        $product_url = trim( $d['product_url'] );
        if ( ! $product_url && ! empty( $cfg['deeplink'] ) ) {
            $product_url = $cfg['deeplink'] . rawurlencode( trim( $d['URLShop'] ) );
        }

        // Descrição limpa
        $desc = trim( strip_tags( $d['DescriptionShop'] ) );
        if ( strlen( $desc ) > 1000 ) $desc = substr( $desc, 0, 997 ) . '…';

        return [
            'Unnamed: 0'              => $id_composto,
            'ID-Shop'                 => $id_shop,
            'tax:product_type'        => 'external',
            'store'                   => $store,
            'post_title'              => trim( $d['post_title'] ),
            'Category'                => $category,
            'tax:product_cat'         => $tax_cat,
            'images'                  => $imagem,
            'images_origem'           => $imagem,
            'URLShop'                 => trim( $d['URLShop'] ),
            'product_url'             => $product_url,
            'post_content'            => $desc,
            'DescriptionShop'         => $desc,
            'sale_price'              => $sale,
            'regular_price'           => $regular,
            'StockStatus'             => 'instock',
            'attribute:pa_country'    => '',
            'attribute:pa_region'     => '',
            'attribute:pa_grapes'     => '',
            'attribute:pa_winery'     => trim( $d['attribute:pa_winery'] ),
            'WineStyle(Classificacao)'=> '',
            'attribute:pa_beerstyle'  => '',
            'attribute:pa_beerfeature'=> '',
            'Ano'                     => '',
            'Volume'                  => '',
            'AlcoholContent'          => '',
            'attribute:pa_brandproducer' => '',
            'Color-Visual'            => '',
            'tax:product_tag'         => implode( '|', [
                $store, '', '', '', trim( $d['attribute:pa_winery'] ), '', '', '', '',
            ] ),
        ];
    }
}
