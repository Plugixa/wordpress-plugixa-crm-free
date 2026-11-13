<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\KnowledgeBase;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The knowledge base: articles and the categories they sit in.
 *
 * These are the strings the React admin renders. The client calls t( key, fallback ) and
 * uses the fallback when a key is missing -- which reads correctly in English and therefore
 * hides the fact that the string was never translatable at all. Every key the client uses
 * is listed here, so make-pot can see it and a translator can reach it.
 *
 * GENERATED from the t() calls in the React source. Do not hand-edit: regenerate.
 */
final class Strings {

	/**
	 * @return array<string, string>
	 */
	public static function all(): array {
		return array(
			'all_articles'                => __( 'All', 'plugixa-crm' ),
			'article_body_hint'           => __( 'A plain-text copy is kept for search.', 'plugixa-crm' ),
			'article_portal_visible'      => __( 'Customers can read this in the portal', 'plugixa-crm' ),
			'article_portal_visible_hint' => __( 'Published only makes it visible to your team. Tick this as well before it reaches customers.', 'plugixa-crm' ),
			'article_public_visible'      => __( 'Anyone can read this in the public help centre', 'plugixa-crm' ),
			'article_public_visible_hint' => __( 'Publishes it to the open web, where search engines will index it. Separate from the portal tick above — being readable by your customers does not make an article public.', 'plugixa-crm' ),
			'article_status_archived'     => __( 'Archived', 'plugixa-crm' ),
			'article_status_draft'        => __( 'Draft', 'plugixa-crm' ),
			'article_status_in_review'    => __( 'In review', 'plugixa-crm' ),
			'article_status_published'    => __( 'Published', 'plugixa-crm' ),
			'body'                        => __( 'Article', 'plugixa-crm' ),
			'categories'                  => __( 'Categories', 'plugixa-crm' ),
			'category_actions'            => __( 'Category actions', 'plugixa-crm' ),
			'edit_category'               => __( 'Edit category', 'plugixa-crm' ),
			'expires'                     => __( 'Expires', 'plugixa-crm' ),
			'kb_public'                   => __( 'Publish a public help centre', 'plugixa-crm' ),
			'kb_public_heading'           => __( 'Public help centre', 'plugixa-crm' ),
			'kb_public_hint'              => __( 'Place the [plugixa_crm_kb] shortcode on a page to show it. Only articles ticked "Anyone can read this in the public help centre" appear — being readable in the customer portal is a separate, narrower permission and does not publish an article to the web.', 'plugixa-crm' ),
			'knowledge_base'              => __( 'Knowledge base', 'plugixa-crm' ),
			'language'                    => __( 'Language', 'plugixa-crm' ),
			'list_empty_articles'         => __( 'No articles yet', 'plugixa-crm' ),
			'list_empty_articles_hint'    => __( 'Articles answer common questions — for your team, and for your customers if you publish them.', 'plugixa-crm' ),
			'new_article'                 => __( 'New article', 'plugixa-crm' ),
			'new_category'                => __( 'New category', 'plugixa-crm' ),
			'no_parent'                   => __( 'None', 'plugixa-crm' ),
			'parent_category'             => __( 'Parent category', 'plugixa-crm' ),
			'search_articles'             => __( 'Search articles…', 'plugixa-crm' ),
			'title'                       => __( 'Title', 'plugixa-crm' ),
			'uncategorised'               => __( 'Uncategorised', 'plugixa-crm' ),
			'visible'                     => __( 'Visible', 'plugixa-crm' ),
		);
	}
}
