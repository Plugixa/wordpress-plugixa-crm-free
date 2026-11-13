<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\KnowledgeBase\Frontend;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The public help centre's markup.
 *
 * SERVER-RENDERED, AND THAT IS THE WHOLE DESIGN RATHER THAN A PREFERENCE. `PortalRenderer` builds a
 * shell and lets JavaScript fill it, which is right for a portal: the content is per-customer and
 * must never be cached with the page. This is the opposite case in every respect. The content is the
 * same for everybody, it SHOULD be cached with the page, and the only reason to publish a help
 * centre at all is so that somebody searching the web for their problem finds the answer. A help
 * centre assembled in the browser is invisible to search engines, which removes the point of it.
 *
 * SO IT WORKS WITHOUT JAVASCRIPT, END TO END. Search is a GET form, categories are links, and one
 * article is a URL you can send to somebody. There is a stylesheet and no script at all.
 *
 * THE QUERY PARAMETERS ARE READ WITHOUT A NONCE, DELIBERATELY. Everything here is a read on public
 * content, there is no state to change and no session to forge, and the page is meant to be
 * aggressively cached and linked to from outside — a nonce would be either identical for everybody
 * or stale in the cache. Every value is cast and every output escaped, which is the actual defence.
 */
final class KbRenderer {

	/** The article to show. */
	public const PARAM_ARTICLE = 'kb';

	/** The search term. */
	public const PARAM_SEARCH = 'kb_s';

	/** The category to filter by. */
	public const PARAM_CATEGORY = 'kb_cat';

	public function __construct( private readonly PublicArticles $articles ) {}

	public function render(): string {
		if ( ! PublicArticles::enabled() ) {
			return '';
		}

		$article = $this->param_int( self::PARAM_ARTICLE );

		$out = '<div class="plugixa-crm-kb">';

		if ( $article > 0 ) {
			return $out . $this->article( $article ) . '</div>';
		}

		$search   = $this->param_text( self::PARAM_SEARCH );
		$category = $this->param_int( self::PARAM_CATEGORY );

		$out .= $this->search_form( $search );
		$out .= $this->categories( $category );
		$out .= $this->list( $search, $category );

		return $out . '</div>';
	}

	/**
	 * One article, in full.
	 */
	private function article( int $id ): string {
		$article = $this->articles->find( $id );

		if ( null === $article ) {
			/*
			 * The same answer for "no such article", "not published" and "not public". Telling them
			 * apart would let anybody walk the id space and count the company's internal runbooks.
			 */
			return '<p class="plugixa-crm-kb__empty">'
				. esc_html__( 'That article could not be found.', 'plugixa-crm' ) . '</p>'
				. $this->back_link();
		}

		return '<article class="plugixa-crm-kb__article">'
			. '<h2 class="plugixa-crm-kb__title">' . esc_html( (string) $article['name'] ) . '</h2>'
			// wp_kses_post, not raw: the body is staff-authored HTML, but "staff-authored" is a
			// statement about who typed it, not about what a compromised or careless account can
			// type — and this is the one screen where it is read by the whole internet.
			. '<div class="plugixa-crm-kb__body">' . wp_kses_post( (string) $article['body'] ) . '</div>'
			. '</article>'
			. $this->back_link();
	}

	private function back_link(): string {
		return '<p class="plugixa-crm-kb__back"><a href="' . esc_url( $this->page_url() ) . '">'
			. esc_html__( 'All articles', 'plugixa-crm' ) . '</a></p>';
	}

	private function search_form( string $search ): string {
		return '<form class="plugixa-crm-kb__search" method="get" action="' . esc_url( $this->page_url() ) . '">'
			. '<label class="screen-reader-text" for="plugixa-crm-kb-search">'
			. esc_html__( 'Search help articles', 'plugixa-crm' ) . '</label>'
			. '<input id="plugixa-crm-kb-search" type="search" name="' . esc_attr( self::PARAM_SEARCH ) . '"'
			. ' value="' . esc_attr( $search ) . '"'
			. ' placeholder="' . esc_attr__( 'Search help articles…', 'plugixa-crm' ) . '">'
			. '<button type="submit">' . esc_html__( 'Search', 'plugixa-crm' ) . '</button>'
			. '</form>';
	}

	private function categories( int $current ): string {
		$categories = $this->articles->categories();

		if ( array() === $categories ) {
			return '';
		}

		$out = '<nav class="plugixa-crm-kb__categories"><ul>';

		$out .= '<li' . ( 0 === $current ? ' class="is-current"' : '' ) . '>'
			. '<a href="' . esc_url( $this->page_url() ) . '">'
			. esc_html__( 'All', 'plugixa-crm' ) . '</a></li>';

		foreach ( $categories as $category ) {
			$url = add_query_arg( self::PARAM_CATEGORY, (int) $category['id'], $this->page_url() );

			$out .= '<li' . ( (int) $category['id'] === $current ? ' class="is-current"' : '' ) . '>'
				. '<a href="' . esc_url( $url ) . '">' . esc_html( (string) $category['name'] ) . '</a>'
				. ' <span class="plugixa-crm-kb__count">' . esc_html( (string) (int) $category['articles'] ) . '</span>'
				. '</li>';
		}

		return $out . '</ul></nav>';
	}

	private function list( string $search, int $category ): string {
		$articles = $this->articles->all( $search, $category );

		if ( array() === $articles ) {
			return '<p class="plugixa-crm-kb__empty">'
				. ( '' !== $search
					? esc_html__( 'Nothing matched your search.', 'plugixa-crm' )
					: esc_html__( 'There are no help articles yet.', 'plugixa-crm' ) )
				. '</p>';
		}

		$out = '<ul class="plugixa-crm-kb__list">';

		foreach ( $articles as $article ) {
			$url = add_query_arg( self::PARAM_ARTICLE, (int) $article['id'], $this->page_url() );

			$out .= '<li class="plugixa-crm-kb__item">'
				. '<a href="' . esc_url( $url ) . '">' . esc_html( (string) $article['name'] ) . '</a>'
				. '<p class="plugixa-crm-kb__excerpt">' . esc_html( $this->excerpt( (string) $article['body'] ) ) . '</p>'
				. '</li>';
		}

		return $out . '</ul>';
	}

	/**
	 * A plain-text opening line for the list.
	 *
	 * `wp_strip_all_tags` before trimming, not after: cutting HTML at a character count leaves an
	 * unclosed tag, and an unclosed tag in a list swallows everything after it.
	 *
	 * @param string $body The article's HTML.
	 */
	private function excerpt( string $body ): string {
		$text = trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $body ) ) );

		return mb_strimwidth( $text, 0, 180, '…' );
	}

	/**
	 * The page the help centre is on.
	 *
	 * The permalink of the post being rendered, never the requested URI: the URI carries whatever a
	 * visitor put in it, and this value is interpolated into every link and the search form's
	 * action. A permalink cannot be anything but ours.
	 */
	private function page_url(): string {
		$post = get_post();

		if ( $post instanceof \WP_Post ) {
			$link = get_permalink( $post );

			if ( is_string( $link ) && '' !== $link ) {
				return $link;
			}
		}

		return home_url( '/' );
	}

	/**
	 * @param string $key Query parameter name.
	 */
	private function param_int( string $key ): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read on public content; see the class docblock for why there is no nonce.
		return isset( $_GET[ $key ] ) ? absint( wp_unslash( $_GET[ $key ] ) ) : 0;
	}

	/**
	 * @param string $key Query parameter name.
	 */
	private function param_text( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read on public content; see the class docblock for why there is no nonce.
		return isset( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( (string) $_GET[ $key ] ) ) : '';
	}
}
