<?php
defined( 'ABSPATH' ) || exit;

/**
 * Drinko Fetcher — v1.1.0
 *
 * get() é o único método de fetch — Wine, Evino e qualquer loja HTML.
 * paginated_url() delega ao Drinko_Stores::build_page_url() para
 * respeitar o tipo de paginação de cada loja (query, path, suffix_html).
 */
class Drinko_Fetcher {

	private static array $headers = [
		'User-Agent'      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
		'Accept-Language' => 'pt-BR,pt;q=0.9',
		'Accept'          => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
	];

	/**
	 * GET com retry e backoff linear.
	 * Retorna o HTML como string ou false em caso de falha.
	 */
	public static function get( string $url, int $tentativas = 3, int $delay_ms = 1500 ) {
		for ( $i = 0; $i < $tentativas; $i++ ) {
			if ( $i > 0 ) {
				usleep( $delay_ms * 1000 * $i );
			}

			$headers = self::$headers;
			// Endpoint JSON (Shopify) — informa que aceita JSON
			if ( str_contains( $url, '.json' ) ) {
				$headers['Accept'] = 'application/json, */*;q=0.8';
			}
			$response = wp_remote_get( $url, [
				'headers'   => $headers,
				'timeout'   => 30,
				'sslverify' => false,
			] );

			if ( is_wp_error( $response ) ) {
				error_log( '[Drinko Crawler] Tentativa ' . $i . ': ' . $response->get_error_message() . ' — ' . $url );
				continue;
			}

			$code = wp_remote_retrieve_response_code( $response );
			if ( $code === 200 ) {
				return wp_remote_retrieve_body( $response );
			}

			error_log( '[Drinko Crawler] HTTP ' . $code . ' em ' . $url );
		}

		return false;
	}

	/**
	 * Monta URL paginada delegando ao Drinko_Stores::build_page_url().
	 * Suporta: query (?param=N), path (/page/N/), suffix_html (-pN.html).
	 */
	public static function paginated_url( array $cfg, string $base_path, int $page ): string {
		$url = rtrim( $cfg['base_url'], '/' ) . $base_path;
		// Para Shopify JSON, build_page_url trata tudo (inclusive página 1)
		if ( ( $cfg['paginacao'] ?? '' ) === 'shopify_json' ) {
			return Drinko_Stores::build_page_url( $url, $page, $cfg );
		}
		if ( $page <= 1 ) return $url;
		return Drinko_Stores::build_page_url( $url, $page, $cfg );
	}
}