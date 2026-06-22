<?php
defined( 'ABSPATH' ) || exit;

/**
 * Drinko Parser — v1.6.2
 *
 * Wine  → listing: preg_match_all de ld+json, filtra @type=Product (cada produto é um <script> separado)
 * Evino → listing: ld+json array de produtos (script #5, ~30k chars com 47+ SKUs por página)
 *          fallback: var TC = {...impressions...}
 *          fallback2: window.__PRELOADED_STATE__
 */
class Drinko_Parser {

	public static function empty_row_public(): array {
		return self::empty_row();
	}

	public static function finaliza_public( array $row, array $cfg, string $loja, string $categoria ): array {
		return self::finaliza( $row, $cfg, $loja, $categoria );
	}

	// ── Dispatch ─────────────────────────────────────────────────────────

	public static function listing( string $loja, string $html, string $base_url ): array {
		$method = "listing_{$loja}";
		return method_exists( __CLASS__, $method )
			? self::$method( $html, $base_url )
			: [];
	}

	public static function detail( string $loja, string $html, string $url, array $cfg, string $categoria ): array {
		$method = "detail_{$loja}";
		$row = method_exists( __CLASS__, $method )
			? self::$method( $html, $url, $cfg )
			: self::detail_generico( $html, $url, $cfg );

		return self::finaliza( $row, $cfg, $loja, $categoria );
	}

	// ════════════════════════════════════════════════════════════════════
	// WINE
	// Cada produto é um <script type="application/ld+json"> separado.
	// preg_match pega só o primeiro (FAQ) — precisa preg_match_all + filtro.
	// 12 produtos por página, paginação ?pagina=N
	// ════════════════════════════════════════════════════════════════════

	private static function listing_wine( string $html, string $base ): array {
		$results = [];
		$seen    = [];

		// Índice de países por prod_id extraídos do HTML dos cards
		// <img ... data-country="Chile" data-sku="31727" ...>
		$country_by_id = [];
		if ( preg_match_all( '#data-sku=["\'](\d+)["\'][^>]*data-country=["\']([^"\']+)["\']#', $html, $cm )
		  || preg_match_all( '#data-country=["\']([^"\']+)["\'][^>]*data-sku=["\'](\d+)["\']#', $html, $cm2 ) ) {
			if ( isset( $cm[1] ) ) {
				foreach ( $cm[1] as $k => $id ) {
					$country_by_id[ $id ] = html_entity_decode( $cm[2][ $k ] ?? '', ENT_QUOTES, 'UTF-8' );
				}
			} elseif ( isset( $cm2[1] ) ) {
				foreach ( $cm2[1] as $k => $country ) {
					$country_by_id[ $cm2[2][ $k ] ] = html_entity_decode( $country, ENT_QUOTES, 'UTF-8' );
				}
			}
		}

		// Extrai TODOS os blocos ld+json
		preg_match_all(
			'#<script[^>]+type=["\']application/ld\+json["\'][^>]*>(.*?)</script>#si',
			$html,
			$matches
		);

		foreach ( $matches[1] as $raw ) {
			$data = json_decode( trim( $raw ), true );
			if ( ! $data ) continue;

			// Cada produto é um objeto único — ignora arrays e não-Products
			if ( ! isset( $data['@type'] ) || $data['@type'] !== 'Product' ) continue;

			$prod_url = $data['url'] ?? '';
			if ( $prod_url && ! str_starts_with( $prod_url, 'http' ) ) {
				$prod_url = 'https://www.wine.com.br' . $prod_url;
			}

			// ID: /prod31727.html → 31727
			$prod_id = '';
			if ( preg_match( '#/prod(\d+)#', $prod_url, $m ) ) {
				$prod_id = $m[1];
			}

			if ( ! $prod_id || isset( $seen[ $prod_id ] ) ) continue;
			$seen[ $prod_id ] = true;

			// Skip kits — não importar produtos do tipo kit
			$nome_produto = $data['name'] ?? '';
			if ( stripos( $nome_produto, 'kit' ) !== false ) continue;

			$offer    = $data['offers'] ?? [];
			$price    = self::preco( (string) ( $offer['price'] ?? '' ) );
			$in_stock = isset( $offer['availability'] )
				? ( stripos( $offer['availability'], 'InStock' ) !== false ? 'instock' : 'outofstock' )
				: '';

			// Imagem em alta resolução
			$image = $data['image'] ?? '';
			if ( $image ) {
				$image = preg_replace( '#[,/]h=\d+#', ',h=600', $image );
			}

			// País vem do HTML do card (data-country), não do ld+json
			$country = $country_by_id[ $prod_id ] ?? '';

			// Vinícola vem da brand do ld+json
			$winery = $data['brand']['name'] ?? '';

			// Descrição
			$desc = strip_tags( $data['description'] ?? '' );

			$results[] = [
				'url' => $prod_url,
				'id'  => $prod_id,
				'_inline' => [
					'ID-Shop'              => $prod_id,
					'post_title'           => $nome_produto,
					'sale_price'           => $price,
					'regular_price'        => $regular_price ?: $price,
					'images'               => $image,
					'images_origem'        => $image,
					'StockStatus'          => $in_stock,
					'attribute:pa_winery'  => $winery,
					'attribute:pa_country' => $country,
					'attribute:pa_region'  => '', // só disponível na página de detalhe
					'attribute:pa_grapes'  => '', // só disponível na página de detalhe
					'DescriptionShop'      => $desc,
					'URLShop'              => $prod_url,
				],
			];
		}

		return $results;
	}

	private static function detail_wine( string $html, string $url, array $cfg ): array {
		$row = self::empty_row();

		preg_match_all(
			'#<script[^>]+type=["\']application/ld\+json["\'][^>]*>(.*?)</script>#si',
			$html,
			$matches
		);
		foreach ( $matches[1] as $raw ) {
			$data = json_decode( trim( $raw ), true );
			if ( ! $data || ( $data['@type'] ?? '' ) !== 'Product' ) continue;

			$row['post_title']      = $data['name'] ?? '';
			$row['DescriptionShop'] = strip_tags( $data['description'] ?? '' );
			$row['images']          = $data['image'] ?? '';
			$row['images_origem']   = $row['images'];

			$offer = $data['offers'] ?? [];
			$row['sale_price']    = self::preco( (string) ( $offer['price'] ?? '' ) );
			$row['regular_price'] = $row['sale_price'];
			$row['StockStatus']   = isset( $offer['availability'] )
				? ( stripos( $offer['availability'], 'InStock' ) !== false ? 'instock' : 'outofstock' )
				: '';

			$row['attribute:pa_winery'] = $data['brand']['name'] ?? '';

			if ( preg_match( '#/prod(\d+)#', $data['url'] ?? $url, $m ) ) {
				$row['ID-Shop'] = $m[1];
			}
			break;
		}

		// Complementa com ficha técnica
		$dom   = self::dom( $html );
		$xpath = new DOMXPath( $dom );
		self::parse_attrs_table( $xpath, $row );
		self::parse_attrs_list( $xpath, $row );

		if ( ! $row['DescriptionShop'] ) {
			$row['DescriptionShop'] = self::xval( $xpath,
				'//*[contains(@class,"description")]//p[1] | //*[@itemprop="description"]' );
		}
		if ( ! $row['ID-Shop'] ) {
			preg_match( '#/prod(\d+)#', $url, $m );
			$row['ID-Shop'] = $m[1] ?? '';
		}
		if ( $row['images'] ) {
			$row['images']        = preg_replace( '#[,/]h=\d+#', ',h=600', $row['images'] );
			$row['images_origem'] = $row['images'];
		}

		// Preço original (riscado) — script inline do dataLayer da Wine
		// Padrão: itemObject.price = '69.90'  (1ª atribuição = preço cheio)
		//         itemObject.price = "29.90"  (2ª = sócio, sobrescreve)
		// Primeira atribuição = regular_price correto para exibir riscado no Drinko.
		if ( preg_match( '#itemObject\.price\s*=\s*[\'"](\d+[.,]\d+)[\'"]#', $html, $pm ) ) {
			$full_price = self::preco( $pm[1] );
			if ( $full_price && $full_price !== $row['sale_price'] ) {
				$row['regular_price'] = $full_price;
			}
		}

		$row['URLShop'] = $url;
		return $row;
	}

	// ════════════════════════════════════════════════════════════════════
	// DESCORCHA (Shopify)
	// Endpoint: /collections/{handle}/products.json?limit=250&page=N
	// Retorna JSON — o "html" recebido aqui já é o body JSON do endpoint.
	// Tags do produto: "Pais_Argentina", "Uva_Malbec", "Regiao_Mendoza" etc.
	// ════════════════════════════════════════════════════════════════════

	private static function listing_descorcha( string $json, string $base ): array {
		$data = json_decode( $json, true );
		if ( ! $data || empty( $data['products'] ) ) return [];

		$results = [];

		foreach ( $data['products'] as $prod ) {
			$titulo = trim( $prod['title'] ?? '' );
			if ( ! $titulo ) continue;

			// Skip kits
			if ( stripos( $titulo, 'kit' ) !== false ) continue;

			$handle   = $prod['handle'] ?? '';
			$prod_url = $base . '/products/' . $handle;
			$sku      = 'DESC-' . ( $prod['id'] ?? $handle );

			// Preço: primeiro variant disponível
			$price         = '';
			$regular_price = '';
			$in_stock      = 'outofstock';
			foreach ( $prod['variants'] ?? [] as $variant ) {
				if ( $variant['available'] ?? false ) {
					$in_stock = 'instock';
				}
				if ( ! $price && isset( $variant['price'] ) ) {
					// /products.json retorna preço como string decimal: "104.90"
					$raw = (string) $variant['price'];
					$price = number_format( (float) str_replace( ',', '.', $raw ), 2, '.', '' );
				}
				if ( ! $regular_price && ! empty( $variant['compare_at_price'] ) ) {
					$raw_reg       = (string) $variant['compare_at_price'];
					$regular_price = number_format( (float) str_replace( ',', '.', $raw_reg ), 2, '.', '' );
				}
			}

			// Skip produtos esgotados
			if ( $in_stock !== 'instock' ) continue;

			// Imagem
			$image = $prod['images'][0]['src'] ?? '';

			// Descrição — limpar HTML, entidades e truncar para evitar problemas no insert
			$desc_raw = $prod['body_html'] ?? '';
			$desc     = wp_strip_all_tags( html_entity_decode( $desc_raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			$desc     = preg_replace( '/\s+/', ' ', trim( $desc ) );
			$desc     = mb_substr( $desc, 0, 800 );

			// Tags → país, uva, região, vinícola
			// A Descorcha usa tags como "Pais_Argentina", "Uva_Malbec",
			// "Regiao_Mendoza", "Vinicola_Zuccardi" — verificar com get_tags_map
			$tags    = $prod['tags'] ?? [];
			$country = '';
			$grapes  = [];
			$region  = '';
			$winery  = $prod['vendor'] ?? ''; // vendor = vinícola no Shopify

			// Mapa de tags Descorcha → país (formato: vinhos_chilenos, vinhos_argentinos, etc.)
			static $pais_map = [
				'chilenos'    => 'Chile',       'chileno'      => 'Chile',
				'argentinos'  => 'Argentina',   'argentino'    => 'Argentina',
				'portugueses' => 'Portugal',    'portugues'    => 'Portugal',
				'italianos'   => 'Itália',      'italiano'     => 'Itália',
				'franceses'   => 'França',      'frances'      => 'França',
				'espanhois'   => 'Espanha',     'espanhol'     => 'Espanha',
				'brasileiros' => 'Brasil',      'brasileiro'   => 'Brasil',
				'sul_africanos' => 'África do Sul',
				'australianos'  => 'Austrália',
				'uruguaios'     => 'Uruguai',
				'americanos'    => 'Estados Unidos',
			];
			// Mapa de tags → uvas (formato: cabernet_sauvignon, malbec, etc.)
			static $uva_map = [
				'cabernet_sauvignon'  => 'Cabernet Sauvignon',
				'cabernet_franc'      => 'Cabernet Franc',
				'carmenere'           => 'Carménère',
				'malbec'              => 'Malbec',
				'merlot'              => 'Merlot',
				'pinot_noir'          => 'Pinot Noir',
				'syrah'               => 'Syrah',
				'shiraz'              => 'Shiraz',
				'tempranillo'         => 'Tempranillo',
				'chardonnay'          => 'Chardonnay',
				'sauvignon_blanc'     => 'Sauvignon Blanc',
				'riesling'            => 'Riesling',
				'gewurztraminer'      => 'Gewürztraminer',
				'viognier'            => 'Viognier',
				'torrontes'           => 'Torrontés',
				'tannat'              => 'Tannat',
				'carignane'           => 'Carignan',
				'grenache'            => 'Grenache',
				'sangiovese'          => 'Sangiovese',
				'nebbiolo'            => 'Nebbiolo',
				'barbera'             => 'Barbera',
				'primitivo'           => 'Primitivo',
				'pinotage'            => 'Pinotage',
				'zinfandel'           => 'Zinfandel',
				'garnacha'            => 'Garnacha',
				'monastrell'          => 'Monastrell',
				'touriga_nacional'    => 'Touriga Nacional',
				'pinot_grigio'        => 'Pinot Grigio',
				'albarino'            => 'Albariño',
			];

			foreach ( $tags as $tag ) {
				$tag_clean = trim( strtolower( $tag ) );
				$tag_clean = preg_replace( '/\s+/', '_', $tag_clean ); // normaliza espaços

				// Formato com prefixo explícito (ex: "pais_chile", "uva_malbec")
				if ( preg_match( '/^pa[íi]s[_\-:\s]+(.+)$/iu', $tag, $m ) ) {
					$country = trim( $m[1] );
				} elseif ( preg_match( '/^uvas?[_\-:\s]+(.+)$/iu', $tag, $m ) ) {
					$grapes[] = trim( $m[1] );
				} elseif ( preg_match( '/^cepas?[_\-:\s]+(.+)$/iu', $tag, $m ) ) {
					$grapes[] = trim( $m[1] );
				} elseif ( preg_match( '/^castas?[_\-:\s]+(.+)$/iu', $tag, $m ) ) {
					$grapes[] = trim( $m[1] );
				} elseif ( preg_match( '/^regi[aã]o[_\-:\s]+(.+)$/iu', $tag, $m ) ) {
					$region = trim( $m[1] );
				} elseif ( preg_match( '/^vin[íi]cola[_\-:\s]+(.+)$/iu', $tag, $m ) ) {
					$winery = trim( $m[1] );
				}

				// Formato Descorcha: "vinhos_chilenos" → Chile
				if ( ! $country ) {
					foreach ( $pais_map as $slug => $nome ) {
						if ( str_contains( $tag_clean, $slug ) ) {
							$country = $nome;
							break;
						}
					}
				}

				// Formato Descorcha: "cabernet_sauvignon" → Cabernet Sauvignon
				if ( isset( $uva_map[ $tag_clean ] ) ) {
					$grapes[] = $uva_map[ $tag_clean ];
				}
			}

			$results[] = [
				'url' => $prod_url,
				'id'  => $sku,
				'_inline' => [
					'ID-Shop'              => (string) ( $prod['id'] ?? '' ),
					'post_title'           => $titulo,
					'sale_price'           => $price,
					'regular_price'        => $regular_price ?: $price,
					'images'               => $image,
					'images_origem'        => $image,
					'StockStatus'          => $in_stock,
					'attribute:pa_country' => $country,
					'attribute:pa_region'  => $region,
					'attribute:pa_grapes'  => implode( '|', array_filter( $grapes ) ),
					'attribute:pa_winery'  => $winery,
					'DescriptionShop'      => mb_substr( $desc, 0, 1000 ),
					'URLShop'              => $prod_url,
				],
			];
		}

		return $results;
	}

	// ════════════════════════════════════════════════════════════════════
	// EVINO
	// Fonte primária: ld+json array de Products (script ~30k chars)
	//   — cada item tem sku, name, image, url, offers.price
	// Fonte secundária: var TC = {...impressions...} (tem país, validForSale)
	// Fonte terciária: window.__PRELOADED_STATE__ (139k, tem tudo)
	// ════════════════════════════════════════════════════════════════════

	private static function listing_evino( string $html, string $base ): array {
		$results = [];

		// ── Fonte 1: ld+json array de Products (~30k chars, 47 SKUs/pag) ─
		preg_match_all(
			'#<script[^>]+type=["\']application/ld\+json["\'][^>]*>(.*?)</script>#si',
			$html,
			$matches
		);

		foreach ( $matches[1] as $raw ) {
			$data = json_decode( trim( $raw ), true );
			if ( ! $data || ! is_array( $data ) ) continue;
			if ( ! isset( $data[0]['@type'] ) || $data[0]['@type'] !== 'Product' ) continue;

			foreach ( $data as $prod ) {
				if ( ( $prod['@type'] ?? '' ) !== 'Product' ) continue;
				$sku = (string) ( $prod['sku'] ?? '' );
				if ( ! $sku || isset( $results[ $sku ] ) ) continue;

				// Skip kits — não importar produtos do tipo kit
				if ( stripos( $prod['name'] ?? '', 'kit' ) !== false ) continue;

				$prod_url = $prod['url'] ?? '';
				if ( $prod_url && ! str_starts_with( $prod_url, 'http' ) ) {
					$prod_url = 'https://www.evino.com.br' . $prod_url;
				}

				$offer     = $prod['offers'] ?? [];
				$price_raw = (string) ( $offer['price'] ?? '' );
				$sale_price = is_numeric( $price_raw ) && (float) $price_raw > 1000
					? number_format( (float) $price_raw / 100, 2, '.', '' )
					: self::preco( $price_raw );

				$in_stock = isset( $offer['availability'] )
					? ( stripos( $offer['availability'], 'InStock' ) !== false ? 'instock' : 'outofstock' )
					: '';

				$image_raw = $prod['image'] ?? '';
				if ( $image_raw && str_starts_with( $image_raw, '//' ) ) {
					$image_raw = 'https:' . $image_raw;
				}
				$image = $image_raw ?: "https://img.evino.com.br/evino/image/upload/t_bottle_mid,f_auto/v1/products/{$sku}-standing-front.jpg";

				$results[ $sku ] = [
					'url' => $prod_url,
					'id'  => $sku,
					'_inline' => [
						'ID-Shop'              => $sku,
						'post_title'           => $prod['name'] ?? '',
						'sale_price'           => $sale_price,
						'regular_price'        => $sale_price, // complementado pelo TC
						'images'               => $image,
						'images_origem'        => $image,
						'StockStatus'          => $in_stock,
						'attribute:pa_country' => '',
						'attribute:pa_region'  => '',
						'attribute:pa_grapes'  => '',
						'attribute:pa_winery'  => $prod['brand']['name'] ?? '',
						'URLShop'              => $prod_url,
					],
				];
			}
			break;
		}

		// ── Fonte 2: var TC — complementa regular_price e atributos ──────
		// Estratégia: extrair o JSON do TC com regex robusto, fazer json_decode
		// e acessar impressions.general diretamente (evita regex aninhado em array).
		$general = self::extract_tc_general( $html );
		if ( $general ) {
			foreach ( $general as $item ) {
				$sku = (string) ( $item['sku'] ?? '' );
				if ( ! $sku ) continue;

				// Skip kits — pelo nome vindo do TC
				if ( stripos( $item['name'] ?? '', 'kit' ) !== false ) continue;

				if ( ! isset( $results[ $sku ] ) ) {
					// Produto não veio do ld+json — cria direto pelo TC
					$prod_url = 'https://www.evino.com.br/' . ltrim( $item['url'] ?? '', '/' );
					$image    = "https://img.evino.com.br/evino/image/upload/t_bottle_mid,f_auto/v1/products/{$sku}-standing-front.jpg";
					$sale     = number_format( ( $item['prices']['sale']        ?? 0 ) / 100, 2, '.', '' );
					$rec      = (int) ( $item['prices']['recommended'] ?? $item['prices']['sale'] ?? 0 );
					$regular  = number_format( $rec / 100, 2, '.', '' );
					$results[ $sku ] = [
						'url' => $prod_url,
						'id'  => $sku,
						'_inline' => [
							'ID-Shop'              => $sku,
							'post_title'           => $item['name'] ?? '',
							'sale_price'           => $sale,
							'regular_price'        => $regular,
							'images'               => $image,
							'images_origem'        => $image,
							'StockStatus'          => ( $item['validForSale'] ?? false ) ? 'instock' : 'outofstock',
							'attribute:pa_country' => $item['countries'][0]['name']  ?? '',
							'attribute:pa_region'  => $item['producer']['region']    ?? '',
							'attribute:pa_grapes'  => str_replace( ', ', '|', $item['grapeList'] ?? '' ),
							'attribute:pa_winery'  => $item['producer']['winery']    ?? '',
							'URLShop'              => $prod_url,
						],
					];
					continue;
				}

				// Complementa entrada existente (veio do ld+json)
				$r = &$results[ $sku ]['_inline'];

				// Preço original (recommended em centavos, >= sale = válido)
				$rec_cents = (int) ( $item['prices']['recommended'] ?? 0 );
				if ( $rec_cents > 0 ) {
					$regular = number_format( $rec_cents / 100, 2, '.', '' );
					if ( (float) $regular >= (float) $r['sale_price'] ) {
						$r['regular_price'] = $regular;
					}
				}
				// Stock
				if ( $r['StockStatus'] === '' ) {
					$r['StockStatus'] = ( $item['validForSale'] ?? false ) ? 'instock' : 'outofstock';
				}
				// Atributos — preenche apenas se vazio
				if ( ! $r['attribute:pa_country'] ) $r['attribute:pa_country'] = $item['countries'][0]['name']  ?? '';
				if ( ! $r['attribute:pa_region'] )  $r['attribute:pa_region']  = $item['producer']['region']    ?? '';
				if ( ! $r['attribute:pa_grapes'] )  $r['attribute:pa_grapes']  = str_replace( ', ', '|', $item['grapeList'] ?? '' );
				if ( ! $r['attribute:pa_winery'] )  $r['attribute:pa_winery']  = $item['producer']['winery']    ?? '';
				unset( $r );
			}
		}

		return array_values( $results );
	}

		private static function detail_evino( string $html, string $url, array $cfg ): array {
		$row = self::empty_row();

		// ld+json individual de produto
		preg_match_all(
			'#<script[^>]+type=["\']application/ld\+json["\'][^>]*>(.*?)</script>#si',
			$html,
			$matches
		);
		foreach ( $matches[1] as $raw ) {
			$data = json_decode( trim( $raw ), true );
			if ( ! $data ) continue;
			// Pode ser objeto único ou array
			$item = isset( $data[0] ) ? $data[0] : $data;
			if ( ( $item['@type'] ?? '' ) !== 'Product' ) continue;

			$row['post_title']    = $item['name'] ?? '';
			$row['images']        = ( str_starts_with( $item['image'] ?? '', '//' ) ? 'https:' : '' ) . ( $item['image'] ?? '' );
			$row['images_origem'] = $row['images'];
			$offer = $item['offers'] ?? [];
			$row['sale_price']    = self::preco( (string) ( $offer['price'] ?? '' ) );
			$row['regular_price'] = $row['sale_price'];
			$row['StockStatus']   = isset( $offer['availability'] )
				? ( stripos( $offer['availability'], 'InStock' ) !== false ? 'instock' : 'outofstock' )
				: '';
			break;
		}

		if ( preg_match( '#(\d{5,7})(?:\.html)?$#', $url, $m ) ) {
			$row['ID-Shop'] = $m[1];
		}
		if ( $row['ID-Shop'] && ! $row['images'] ) {
			$row['images']        = "https://img.evino.com.br/evino/image/upload/t_bottle_mid,f_auto/v1/products/{$row['ID-Shop']}-standing-front.jpg";
			$row['images_origem'] = $row['images'];
		}

		$dom   = self::dom( $html );
		$xpath = new DOMXPath( $dom );
		if ( ! $row['post_title'] ) $row['post_title'] = self::xval( $xpath, '//h1' );
		if ( ! $row['sale_price'] ) {
			$row['sale_price'] = self::preco( self::xval( $xpath,
				'//*[contains(@class,"sale-price")] | //*[@itemprop="price"] | //*[contains(@class,"product-price")]' ) );
		}
		self::parse_attrs_list( $xpath, $row );
		self::parse_attrs_table( $xpath, $row );

		$row['URLShop'] = $url;
		return $row;
	}

	// ════════════════════════════════════════════════════════════════════
	// CARREFOUR (placeholder)
	// ════════════════════════════════════════════════════════════════════

	private static function listing_carrefour( string $html, string $base ): array {
		return [];
	}

	private static function detail_carrefour( string $html, string $url, array $cfg ): array {
		return self::empty_row();
	}

	// ════════════════════════════════════════════════════════════════════
	// DECANTER
	// ════════════════════════════════════════════════════════════════════

	private static function listing_decanter( string $html, string $base ): array {
		$dom   = self::dom( $html );
		$xpath = new DOMXPath( $dom );
		$links = [];
		$nodes = $xpath->query(
			'//a[contains(@href,"decanter.com.br") and (contains(@href,"/produto") or contains(@href,"/vinho"))]
			| //a[contains(@href,"/produto/")]
			| //a[contains(@href,"/vinho/")]'
		);
		$seen = [];
		foreach ( $nodes as $node ) {
			$href = self::abs( $node->getAttribute( 'href' ), $base );
			if ( ! preg_match( '#[/-](\d{3,})#', $href, $m ) ) continue;
			if ( isset( $seen[ $m[1] ] ) ) continue;
			$seen[ $m[1] ] = true;
			$links[] = [ 'url' => strtok( $href, '?' ), 'id' => $m[1] ];
		}
		return $links;
	}

	private static function detail_decanter( string $html, string $url, array $cfg ): array {
		$dom   = self::dom( $html );
		$xpath = new DOMXPath( $dom );
		$row   = self::empty_row();
		$row['post_title']  = self::xval( $xpath, '//h1' );
		$row['sale_price']  = self::preco( self::xval( $xpath,
			'//*[contains(@class,"sale") and contains(@class,"price")] | //*[contains(@class,"price")]' ) );
		$row['regular_price'] = self::preco( self::xval( $xpath,
			'//*[contains(@class,"old") and contains(@class,"price")] | //*[contains(@class,"regular") and contains(@class,"price")]' ) );
		if ( ! $row['regular_price'] ) $row['regular_price'] = $row['sale_price'];
		self::parse_attrs_table( $xpath, $row );
		self::parse_attrs_list( $xpath, $row );
		$row['DescriptionShop'] = self::xval( $xpath, '//*[contains(@class,"description")]' );
		$img = self::xval_attr( $xpath, '//*[contains(@class,"product-image")]//img | //*[contains(@class,"gallery")]//img', 'src' );
		$row['images'] = $row['images_origem'] = $img;
		if ( preg_match( '#[/-](\d{3,})#', $url, $m ) ) $row['ID-Shop'] = $m[1];
		$row['URLShop'] = $url;
		return $row;
	}

	// ════════════════════════════════════════════════════════════════════
	// GENÉRICO
	// ════════════════════════════════════════════════════════════════════

	private static function detail_generico( string $html, string $url, array $cfg ): array {
		$dom   = self::dom( $html );
		$xpath = new DOMXPath( $dom );
		$row   = self::empty_row();
		$row['post_title']    = self::xval( $xpath, '//h1' );
		$row['sale_price']    = self::preco( self::xval( $xpath, '//*[@itemprop="price"] | //*[contains(@class,"price")]' ) );
		$row['regular_price'] = $row['sale_price'];
		self::parse_attrs_table( $xpath, $row );
		self::parse_attrs_list( $xpath, $row );
		$img = self::xval_attr( $xpath, '//img[contains(@class,"product")]', 'src' ) ?: self::xval_attr( $xpath, '//img', 'src' );
		$row['images'] = $row['images_origem'] = $img;
		$row['URLShop'] = $url;
		return $row;
	}

	// ════════════════════════════════════════════════════════════════════
	// HELPERS DE ATRIBUTOS
	// ════════════════════════════════════════════════════════════════════

	private static function parse_attrs_table( DOMXPath $xpath, array &$row ): void {
		$rows = $xpath->query( '//table//tr' );
		foreach ( $rows as $tr ) {
			$th = $xpath->query( './/th | ./td[1]', $tr )->item(0);
			$td = $xpath->query( './td[last()]', $tr )->item(0);
			if ( ! $th || ! $td ) continue;
			self::map_attr( trim( $th->textContent ), trim( $td->textContent ), $row );
		}
	}

	private static function parse_attrs_list( DOMXPath $xpath, array &$row ): void {
		$items = $xpath->query(
			'//*[contains(@class,"attribute") or contains(@class,"spec") or contains(@class,"info")]//li
			| //*[contains(@class,"product-attributes")]//li'
		);
		foreach ( $items as $li ) {
			$txt = $li->textContent;
			foreach ( [ ':', '|' ] as $sep ) {
				if ( strpos( $txt, $sep ) !== false ) {
					[ $k, $v ] = array_map( 'trim', explode( $sep, $txt, 2 ) );
					self::map_attr( $k, $v, $row );
					break;
				}
			}
		}
	}

	private static function map_attr( string $k, string $v, array &$row ): void {
		if ( ! $v ) return;
		$k = mb_strtolower( $k );
		if ( str_contains( $k, 'país' ) || str_contains( $k, 'pais' ) || str_contains( $k, 'origem' ) ) {
			$row['attribute:pa_country'] = $v;
		} elseif ( str_contains( $k, 'regi' ) ) {
			$row['attribute:pa_region'] = $v;
		} elseif ( str_contains( $k, 'uva' ) || str_contains( $k, 'casta' ) || str_contains( $k, 'grape' ) ) {
			$row['attribute:pa_grapes'] = str_replace( ', ', '|', $v );
		} elseif ( str_contains( $k, 'viníc' ) || str_contains( $k, 'vinic' ) || str_contains( $k, 'produtor' ) || str_contains( $k, 'winery' ) ) {
			$row['attribute:pa_winery'] = $v;
		} elseif ( str_contains( $k, 'volume' ) || str_contains( $k, 'ml' ) ) {
			$row['Volume'] = $v;
		} elseif ( str_contains( $k, 'safra' ) || str_contains( $k, 'ano' ) || str_contains( $k, 'vintage' ) ) {
			$row['Ano'] = $v;
		} elseif ( str_contains( $k, 'álcool' ) || str_contains( $k, 'alcool' ) || str_contains( $k, 'teor' ) ) {
			$row['AlcoholContent'] = $v;
		}
	}

	// ════════════════════════════════════════════════════════════════════
	// FINALIZA
	// ════════════════════════════════════════════════════════════════════

	private static function finaliza( array $row, array $cfg, string $loja, string $categoria ): array {
		[ $category ] = Drinko_Stores::categoria_feedao( $categoria );
		$row['Category']        = $category;
		$row['tax:product_cat'] = $categoria;

		$id    = (string) ( $row['ID-Shop'] ?? '' );
		$store = $cfg['label'];
		$row['store']            = $store;
		$row['Unnamed: 0']       = $id ? "{$store}-{$id}" : $id;
		$row['tax:product_type'] = 'external';
		$row['URLShop']          = $row['URLShop'] ?? '';
		$row['product_url']      = $cfg['deeplink'] . rawurlencode( $row['URLShop'] );

		if ( empty( $row['post_content'] ) ) {
			$row['post_content'] = self::gera_post_content( $row );
		}
		if ( empty( $row['tax:product_tag'] ) ) {
			$row['tax:product_tag'] = implode( '|', [
				$store,
				$row['attribute:pa_country'] ?? '',
				$row['attribute:pa_region']  ?? '',
				$row['attribute:pa_grapes']  ?? '',
				$row['attribute:pa_winery']  ?? '',
				'', '', '', '',
			] );
		}

		return $row;
	}

	private static function gera_post_content( array $d ): string {
		// Suporta chaves do parser (attribute:pa_*) e da tabela (pa_*)
		$uvas   = str_replace( '|', ' e ', $d['attribute:pa_grapes']  ?? $d['pa_grapes']  ?? '' );
		$pais   = $d['attribute:pa_country'] ?? $d['pa_country'] ?? '';
		$regiao = $d['attribute:pa_region']  ?? $d['pa_region']  ?? '';
		$winery = $d['attribute:pa_winery']  ?? $d['pa_winery']  ?? '';
		$titulo = $d['post_title']           ?? '';
		$cat    = $d['tax:product_cat']      ?? $d['tax_product_cat'] ?? '';

		$tipo = 'vinho';
		if ( stripos( $cat, 'espumante' ) !== false )                                     $tipo = 'espumante';
		elseif ( stripos( $cat, 'licoroso' ) !== false )                                  $tipo = 'vinho licoroso';
		elseif ( stripos( $cat, 'rosé' ) !== false || stripos( $cat, 'rose' ) !== false ) $tipo = 'vinho rosé';
		elseif ( stripos( $cat, 'branco' ) !== false )                                    $tipo = 'vinho branco';
		elseif ( stripos( $cat, 'tinto' ) !== false )                                     $tipo = 'vinho tinto';

		$partes = [ "O {$titulo} é um {$tipo}" ];
		if ( $pais )   $partes[] = "produzido em {$pais}";
		if ( $uvas )   $partes[] = "com as uvas {$uvas}";
		if ( $regiao ) $partes[] = "na região de {$regiao}";
		if ( $winery ) $partes[] = "pela vinícola {$winery}";

		return rtrim( implode( ', ', $partes ), ',' ) . '.';
	}
// ════════════════════════════════════════════════════════════════════
	// EVINO — helper: extrai impressions.general do var TC
	// Usa json_decode progressivo: tenta o bloco inteiro, se falhar
	// trunca no último } antes do ; e tenta de novo.
	// ════════════════════════════════════════════════════════════════════

	private static function extract_tc_general( string $html ): array {
		// Localizar "var TC = {"
		$start = strpos( $html, 'var TC = {' );
		if ( $start === false ) $start = strpos( $html, 'var TC={' );
		if ( $start === false ) return [];

		$start = strpos( $html, '{', $start );
		if ( $start === false ) return [];

		// Percorrer o HTML caractere a caractere contando chaves para achar o fechamento
		$depth = 0;
		$len   = strlen( $html );
		$end   = -1;
		for ( $i = $start; $i < $len; $i++ ) {
			$c = $html[ $i ];
			if ( $c === '{' ) $depth++;
			elseif ( $c === '}' ) {
				$depth--;
				if ( $depth === 0 ) { $end = $i; break; }
			}
		}
		if ( $end === -1 ) return [];

		$json = substr( $html, $start, $end - $start + 1 );
		$tc   = json_decode( $json, true );
		if ( ! $tc ) return [];

		$general = $tc['impressions']['general'] ?? [];
		return is_array( $general ) ? $general : [];
	}

	// ════════════════════════════════════════════════════════════════════
	// DOM / XPATH / UTIL HELPERS
	// ════════════════════════════════════════════════════════════════════

	private static function dom( string $html ): DOMDocument {
		$dom = new DOMDocument();
		libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
		libxml_clear_errors();
		return $dom;
	}

	private static function xval( DOMXPath $xpath, string $query ): string {
		$nodes = $xpath->query( $query );
		if ( ! $nodes || $nodes->length === 0 ) return '';
		return trim( $nodes->item(0)->textContent );
	}

	private static function xval_attr( DOMXPath $xpath, string $query, string $attr ): string {
		$nodes = $xpath->query( $query );
		if ( ! $nodes || $nodes->length === 0 ) return '';
		foreach ( $nodes as $node ) {
			$val = $node->getAttribute( $attr );
			if ( $val && ! str_contains( $val, 'placeholder' ) && ! str_contains( $val, 'loading' ) ) return $val;
			$val = $node->getAttribute( 'data-src' );
			if ( $val ) return $val;
		}
		return '';
	}

	private static function abs( string $url, string $base ): string {
		if ( str_starts_with( $url, 'http' ) ) return $url;
		if ( str_starts_with( $url, '//' ) )   return 'https:' . $url;
		return rtrim( $base, '/' ) . '/' . ltrim( $url, '/' );
	}

	private static function preco( string $txt ): string {
		$txt = preg_replace( '/[R$\s\xc2\xa0]/u', '', $txt );
		if ( preg_match( '/(\d{1,3}(?:\.\d{3})*),(\d{2})/', $txt, $m ) ) {
			return str_replace( '.', '', $m[1] ) . '.' . $m[2];
		}
		if ( preg_match( '/[\d]+[.,]\d+/', $txt, $m ) ) {
			return str_replace( ',', '.', $m[0] );
		}
		return '';
	}

	private static function empty_row(): array {
		return [
			'Unnamed: 0'                 => '',
			'ID-Shop'                    => '',
			'tax:product_type'           => 'external',
			'store'                      => '',
			'post_title'                 => '',
			'Category'                   => '',
			'tax:product_cat'            => '',
			'images'                     => '',
			'images_origem'              => '',
			'URLShop'                    => '',
			'product_url'                => '',
			'post_content'               => '',
			'DescriptionShop'            => '',
			'sale_price'                 => '',
			'regular_price'              => '',
			'StockStatus'                => '',
			'attribute:pa_country'       => '',
			'attribute:pa_region'        => '',
			'attribute:pa_grapes'        => '',
			'attribute:pa_winery'        => '',
			'WineStyle(Classificacao)'   => '',
			'attribute:pa_beerstyle'     => '',
			'attribute:pa_beerfeature'   => '',
			'Ano'                        => '',
			'Volume'                     => '',
			'AlcoholContent'             => '',
			'attribute:pa_brandproducer' => '',
			'Color-Visual'               => '',
			'tax:product_tag'            => '',
		];
	}
}
