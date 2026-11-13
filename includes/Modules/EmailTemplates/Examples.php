<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\EmailTemplates;

use PlugixaCrm\Modules\EmailTemplates\Repositories\TemplateRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Six worked email templates, contributed to the shared example catalogue.
 *
 * WHY THE MODULE OWNS THESE AND NOT CORE. Core runs the seeder but may not name a module, so each
 * module hands over its own examples through `plugixa_crm_examples`. That also puts the content next
 * to the code that has to keep it true: the columns, the placeholder vocabulary and the
 * `body_plain` rule below are all this module's business.
 *
 * THE PLACEHOLDER LANGUAGE IS SINGLE-BRACE `{Role.field}`, and an unknown token is LEFT VISIBLE by
 * {@see Services\PlaceholderRenderer} on purpose. A typo here is therefore not a blank space in a
 * preview — it is literal brace text delivered to a customer. Every token below is one that
 * genuinely resolves in the context the template is meant for:
 *
 *   - `{Person.*}`  whoever the mail is addressed to, so one template serves a contact and a lead
 *   - `{User.*}`    the sender: name, first_name, last_name, email
 *   - `{Case.*}`    only when rendered with a case as the parent, which is exactly what the inbound
 *                   auto-reply does
 *   - `{today}`, `{now}`, `{currentYear}`
 *
 * TWO OF THE SIX SPEAK A DIFFERENT LANGUAGE, and both are marked where they appear: the newsletter
 * is rendered by the campaign builder, and the confirmation email by the lead-capture opt-in
 * service. Neither goes through PlaceholderRenderer at all.
 */
final class Examples {

	/**
	 * Seeded before the other three groups, because a web form references the opt-in template by key.
	 */
	private const ORDER = 10;

	/**
	 * Contribute to the example catalogue.
	 *
	 * @param array<int, array<string, mixed>> $examples Examples contributed so far.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function contribute( array $examples ): array {
		$label = __( 'Email templates', 'plugixa-crm' );

		foreach ( self::templates() as $template ) {
			$examples[] = array(
				'key'    => $template['key'],
				'group'  => 'email_template',
				'label'  => $label,
				'table'  => 'email_templates',
				'order'  => self::ORDER,
				'create' => static function () use ( $template ): int {
					return ( new TemplateRepository() )->insert(
						array(
							'name'    => $template['name'],
							'subject' => $template['subject'],
							'body'    => $template['body'],

							// Derived here because `TemplateService` derives it on a normal save and
							// the repository does not. Skipping it is silent: the template simply
							// ships with an empty plain-text part.
							'body_plain' => trim( wp_strip_all_tags( $template['body'] ) ),

							'is_html' => 1,
							'status'  => 'active',
							'one_off' => 0,
						)
					);
				},
			);
		}

		return $examples;
	}

	/**
	 * @return array<int, array{key: string, name: string, subject: string, body: string}>
	 */
	private static function templates(): array {
		return array(
			array(
				'key'     => 'email.welcome',
				'name'    => __( 'Welcome — enquiry received', 'plugixa-crm' ),
				'subject' => 'Thanks for getting in touch, {Person.first_name}',
				'body'    => '<p>Hi {Person.first_name},</p>
<p>Thanks for getting in touch. Your enquiry has reached the right team and someone will come back to you within one working day.</p>
<p>If anything changes in the meantime, simply reply to this message — it comes straight to me.</p>
<p>Kind regards,<br />
<strong>{User.name}</strong><br />
{User.email}</p>',
			),
			array(
				'key'     => 'email.follow_up',
				'name'    => __( 'Follow-up after a conversation', 'plugixa-crm' ),
				'subject' => 'Following up on our conversation',
				'body'    => '<p>Hi {Person.first_name},</p>
<p>Thank you for your time earlier. To recap what we agreed:</p>
<ul>
<li>I will send through the details we discussed.</li>
<li>You will have a look and let me know what you think.</li>
<li>We will speak again once you have had a chance to review.</li>
</ul>
<p>If I have missed anything, do correct me.</p>
<p>Kind regards,<br />
<strong>{User.name}</strong></p>
<hr />
<p><em>Sent {today}</em></p>',
			),

			/*
			 * Sent from a case, which is the one context in which `{Case.number}` resolves.
			 */
			array(
				'key'     => 'email.case_ack',
				'name'    => __( 'Case acknowledgement', 'plugixa-crm' ),
				'subject' => 'We have received your request — case #{Case.number}',
				'body'    => '<p>Hi {Person.first_name},</p>
<p>Thanks for contacting support. We have logged your request and it is now with our team.</p>
<p><strong>Case #{Case.number}</strong><br />
{Case.name}</p>
<p>Please quote that case number if you reply, and everything will stay on the same thread.</p>
<p>Kind regards,<br />
<strong>{User.name}</strong></p>',
			),
			array(
				'key'     => 'email.proposal_follow_up',
				'name'    => __( 'Proposal sent — follow up', 'plugixa-crm' ),
				'subject' => 'Your proposal',
				'body'    => '<p>Hi {Person.first_name},</p>
<p>I wanted to check whether you had had a chance to look through the proposal I sent.</p>
<p>I am happy to walk through any part of it, or to adjust the scope if something is not quite right. No pressure either way — just let me know where you have got to.</p>
<p>Kind regards,<br />
<strong>{User.name}</strong><br />
{User.email}</p>',
			),

			/*
			 * WRITTEN TO GO TO MANY PEOPLE, SO NO {User.*}: a message sent to a list has no single
			 * sender whose details belong in it. `{unsubscribe_link}` is written in explicitly to show
			 * where it belongs.
			 */
			array(
				'key'     => 'email.newsletter',
				'name'    => __( 'Monthly newsletter', 'plugixa-crm' ),
				'subject' => 'Your {currentYear} update',
				'body'    => '<p>Hi {Person.first_name},</p>
<p>Here is what we have been working on this month.</p>
<h3>Product</h3>
<p>Write a short paragraph about what changed and why it matters to the reader.</p>
<h3>From the team</h3>
<p>One story, one link. Newsletters that try to say five things tend to say none.</p>
<hr />
<p><small>&copy; {currentYear}. You are receiving this because you subscribed.<br />
{unsubscribe_link}</small></p>',
			),

			/*
			 * A DIFFERENT VOCABULARY AGAIN. This one is consumed by `LeadCapture\Services\OptIn`, not
			 * by PlaceholderRenderer, and OptIn speaks bare `{first_name}` with no role prefix.
			 * Writing `{Person.first_name}` here would post literal brace text to a subscriber. The
			 * newsletter web form points its `opt_in_template_id` at this row by key.
			 */
			array(
				'key'     => 'email.optin_confirm',
				'name'    => __( 'Confirm your subscription', 'plugixa-crm' ),
				'subject' => 'Please confirm your email address',
				'body'    => '<p>Hi {first_name},</p>
<p>Almost done. Please confirm you would like to hear from {site_name} by clicking the link below:</p>
<p>{confirm_link}</p>
<p>If you did not ask for this, you can ignore this email and nothing further will happen.</p>
<p>{site_url}</p>',
			),
		);
	}
}
