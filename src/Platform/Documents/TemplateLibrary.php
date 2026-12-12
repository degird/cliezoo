<?php
/**
 * The wider template library: proposals and contracts across studios,
 * marketing, tech, creative work, trades, events and professional services.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Documents;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Each template is written for its trade — what that client asks about,
 * what that work is paid by — and laid out the one way a proposal or a
 * contract reads best, so a fix to the layout reaches all of them.
 * Curated in code for the reason DocumentTemplates gives: an improved
 * wording reaches everybody with the update.
 */
final class TemplateLibrary {

	/**
	 * Every template here, keyed by the name it is asked for by.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function all(): array {
		return array_merge( self::proposals(), self::contracts() );
	}

	/**
	 * A proposal: their problem in their words, how it would go, the band,
	 * what it costs, when it is paid, how the work runs, and the go-ahead.
	 *
	 * @param array<string, mixed> $spec name, category, tags, description, type, asked, approach, phases (when => what),
	 *                                   timeframe, lines (title => optional?), paid (what => percent), terms.
	 * @return array<string, mixed>
	 */
	private static function proposal( array $spec ): array {
		$rows = array();
		foreach ( (array) $spec['lines'] as $title => $optional ) {
			$rows[] = array(
				'title'    => (string) $title,
				'quantity' => 1,
				'rate'     => 0,
			) + ( $optional ? array( 'optional' => true ) : array() );
		}
		$timeline = array();
		foreach ( (array) $spec['phases'] as $when => $what ) {
			$timeline[] = array(
				'when' => (string) $when,
				'what' => (string) $what,
			);
		}
		$paid = array();
		foreach ( (array) $spec['paid'] as $what => $percent ) {
			$paid[] = array(
				'what'    => (string) $what,
				'percent' => (int) $percent,
			);
		}
		return array(
			'name'        => $spec['name'],
			'kind'        => 'proposal',
			'category'    => $spec['category'],
			'tags'        => $spec['tags'],
			'type'        => $spec['type'],
			'description' => $spec['description'],
			'blocks'      => array(
				array(
					'type'    => 'cover',
					'title'   => '{{document.name}}',
					/* translators: the {{names}} in double braces are filled in when the client reads the document, so leave them as they are. */
					'caption' => __( 'Prepared for {{client.name}} by {{workspace.name}}', 'cliezoo' ),
				),
				array(
					'type' => 'heading',
					'text' => __( 'What you asked for', 'cliezoo' ),
				),
				array(
					'type' => 'text',
					'text' => $spec['asked'],
				),
				array(
					'type' => 'heading',
					'text' => __( 'How we would go about it', 'cliezoo' ),
				),
				array(
					'type' => 'text',
					'text' => $spec['approach'],
				),
				array(
					'type' => 'timeline',
					'rows' => $timeline,
				),
				array(
					'type'      => 'band',
					'timeframe' => $spec['timeframe'],
					'show'      => array( 'timeframe', 'delivery', 'total' ),
				),
				array(
					'type' => 'pricing',
					'rows' => $rows,
				),
				array(
					'type'  => 'schedule',
					'title' => __( 'When it is paid', 'cliezoo' ),
					'rows'  => $paid,
				),
				array(
					'type'  => 'terms',
					'title' => __( 'How we work', 'cliezoo' ),
					'text'  => $spec['terms'],
				),
				array(
					'type' => 'accept',
					'text' => __( 'When you are happy with this, say so at the foot of the page and we will get started.', 'cliezoo' ),
				),
			),
		);
	}

	/**
	 * A contract: who it is between, what the work is, its clauses, the
	 * fee, both signatures, and the note that it is a starting point.
	 *
	 * @param array<string, mixed> $spec name, category, tags, description, type, work, clauses (title => text), fee.
	 * @return array<string, mixed>
	 */
	private static function contract( array $spec ): array {
		$blocks = array(
			array(
				'type' => 'heading',
				/* translators: the {{names}} in double braces are filled in when the client reads the document, so leave them as they are. */
				'text' => __( 'Agreement between {{workspace.name}} and {{client.name}}', 'cliezoo' ),
			),
			array(
				'type' => 'text',
				/* translators: the {{names}} in double braces are filled in when the client reads the document, so leave them as they are. */
				'text' => __( 'Reference {{document.number}}. The two of us agree to the following.', 'cliezoo' ),
			),
			array(
				'type'  => 'terms',
				'title' => __( 'The work', 'cliezoo' ),
				'text'  => $spec['work'],
			),
		);
		foreach ( (array) $spec['clauses'] as $title => $text ) {
			$blocks[] = array(
				'type'  => 'terms',
				'title' => (string) $title,
				'text'  => (string) $text,
			);
		}
		if ( '' !== (string) ( $spec['fee'] ?? '' ) ) {
			$blocks[] = array(
				'type' => 'pricing',
				'rows' => array(
					array(
						'title'    => (string) $spec['fee'],
						'quantity' => 1,
						'rate'     => 0,
					),
				),
			);
		}
		foreach ( array(
			'{{client.name}}'    => 'client',
			'{{workspace.name}}' => 'us',
		) as $who => $role ) {
			$blocks[] = array(
				'type'  => 'signature',
				'role'  => $role,
				/* translators: %s: who signs, a {{name}} filled in when the document is read — leave it as it is. */
				'title' => sprintf( __( 'Signed for %s', 'cliezoo' ), $who ),
				'who'   => __( 'Name, position and date', 'cliezoo' ),
			);
		}
		$blocks[] = array(
			'type' => 'text',
			'text' => __( 'This wording is a starting point, not legal advice. Have anything you rely on read by somebody qualified in your own country.', 'cliezoo' ),
		);
		return array(
			'name'        => $spec['name'],
			'kind'        => 'contract',
			'category'    => $spec['category'],
			'tags'        => $spec['tags'],
			'type'        => $spec['type'],
			'description' => $spec['description'],
			'blocks'      => $blocks,
		);
	}

	/**
	 * How proposals usually say the work runs, for those whose own words
	 * would only repeat it.
	 *
	 * @return string
	 */
	private static function usual_terms(): string {
		return __( "Changes within what is described here are part of the work. Anything beyond it is quoted before it starts, never after.\n\nInvoices are payable within thirty days. Work pauses on an overdue invoice rather than stopping, so nobody loses their place.\n\nThe finished work is yours once it is paid for.\n\nEither of us can stop with two weeks' notice in writing; work done up to then is payable.", 'cliezoo' );
	}

	/**
	 * The clauses most contracts share: paying, ownership, confidentiality,
	 * liability and ending it.
	 *
	 * @param string $paying How this one is paid.
	 * @param string $ending How this one ends.
	 * @return array<string, string>
	 */
	private static function usual_clauses( string $paying, string $ending ): array {
		return array(
			__( 'Paying', 'cliezoo' )                 => $paying,
			__( 'Who owns what', 'cliezoo' )          => __( "What we make for you is yours once it has been paid for in full. What we had before — our tools, methods, templates and know-how — stays ours, and you may use whatever of it is built into your work.\n\nWe may show the finished work in our portfolio unless you tell us in writing not to.", 'cliezoo' ),
			__( 'Keeping things private', 'cliezoo' ) => __( 'What either of us learns about the other’s business while working together stays private, during this agreement and after it, unless it was already public or the law requires otherwise.', 'cliezoo' ),
			__( 'Limits', 'cliezoo' )                 => __( 'Neither of us is responsible for losses the other could not reasonably have foreseen. Our total responsibility under this agreement is limited to the fees paid under it in the twelve months before the claim, except where the law does not allow a limit.', 'cliezoo' ),
			__( 'Ending it', 'cliezoo' )              => $ending,
		);
	}

	/**
	 * The proposals.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function proposals(): array {
		$half  = array(
			__( 'On accepting this', 'cliezoo' ) => 50,
			__( 'On handover', 'cliezoo' )       => 50,
		);
		$third = array(
			__( 'On accepting this', 'cliezoo' )     => 40,
			__( 'At the halfway review', 'cliezoo' ) => 30,
			__( 'On handover', 'cliezoo' )           => 30,
		);
		$month = array( __( 'At the start of each month', 'cliezoo' ) => 100 );
		$usual = self::usual_terms();

		$specs = array(
			'website-redesign'    => array(
				'name'        => __( 'Website redesign', 'cliezoo' ),
				'category'    => 'agency',
				'tags'        => array( 'web', 'design' ),
				'type'        => 'website',
				'description' => __( 'A new site on an agreed platform: content first, then design, then build.', 'cliezoo' ),
				'asked'       => __( 'Your site no longer says what you do today, and it is hard to update. You want a site your team can keep current themselves, that works on a phone and brings in enquiries.', 'cliezoo' ),
				'approach'    => __( 'We start from what visitors come to do and write the pages around that before anybody draws a layout. Design follows the content, and the build follows the design, so nothing is made twice.', 'cliezoo' ),
				'phases'      => array(
					__( 'Weeks 1–2', 'cliezoo' ) => __( 'Discovery: goals, visitors, a page map and the content plan.', 'cliezoo' ),
					__( 'Weeks 3–5', 'cliezoo' ) => __( 'Design of the key pages, two rounds of changes.', 'cliezoo' ),
					__( 'Weeks 6–9', 'cliezoo' ) => __( 'Build, content entry and testing on real devices.', 'cliezoo' ),
					__( 'Week 10', 'cliezoo' )   => __( 'Launch, redirects from the old pages, and training.', 'cliezoo' ),
				),
				'timeframe'   => __( 'Ten weeks from the go-ahead', 'cliezoo' ),
				'lines'       => array(
					__( 'Discovery and content plan', 'cliezoo' ) => false,
					__( 'Design', 'cliezoo' )           => false,
					__( 'Build and launch', 'cliezoo' ) => false,
					__( 'Copywriting for the main pages', 'cliezoo' ) => true,
				),
				'paid'        => $third,
				'terms'       => $usual,
			),
			'brand-identity'      => array(
				'name'        => __( 'Brand identity', 'cliezoo' ),
				'category'    => 'creative',
				'tags'        => array( 'branding', 'logo' ),
				'type'        => 'branding',
				'description' => __( 'A name’s look: logo, colours, type and the guidelines to keep it consistent.', 'cliezoo' ),
				'asked'       => __( 'You need a look that matches where the business is going — something that works on a sign, a screen and a business card, and that other people can apply without asking you every time.', 'cliezoo' ),
				'approach'    => __( 'We agree the direction in words first, then show two or three routes, refine one with you, and finish with a short guide that tells anyone how to use it.', 'cliezoo' ),
				'phases'      => array(
					__( 'Week 1', 'cliezoo' )    => __( 'Workshop and a written brief you sign off.', 'cliezoo' ),
					__( 'Weeks 2–3', 'cliezoo' ) => __( 'Two or three routes, presented together.', 'cliezoo' ),
					__( 'Weeks 4–5', 'cliezoo' ) => __( 'One route refined, two rounds of changes.', 'cliezoo' ),
					__( 'Week 6', 'cliezoo' )    => __( 'Final files and the brand guidelines.', 'cliezoo' ),
				),
				'timeframe'   => __( 'Six weeks', 'cliezoo' ),
				'lines'       => array(
					__( 'Brief and workshop', 'cliezoo' ) => false,
					__( 'Logo and visual identity', 'cliezoo' ) => false,
					__( 'Brand guidelines', 'cliezoo' )   => false,
					__( 'Stationery and social templates', 'cliezoo' ) => true,
				),
				'paid'        => $half,
				'terms'       => $usual,
			),
			'ecommerce-build'     => array(
				'name'        => __( 'Online shop build', 'cliezoo' ),
				'category'    => 'tech',
				'tags'        => array( 'ecommerce', 'web' ),
				'type'        => 'website',
				'description' => __( 'A shop that takes payments, handles stock and shipping, and that your team can run.', 'cliezoo' ),
				'asked'       => __( 'You want to sell online without a spreadsheet beside every order: products, payments, shipping rates and stock in one place, with a checkout that people finish.', 'cliezoo' ),
				'approach'    => __( 'We set the shop up on a platform you will own, import your products, connect payments and shipping, then test every route to checkout with real orders before anyone sees it.', 'cliezoo' ),
				'phases'      => array(
					__( 'Weeks 1–2', 'cliezoo' ) => __( 'Catalogue structure, shipping and tax rules agreed.', 'cliezoo' ),
					__( 'Weeks 3–5', 'cliezoo' ) => __( 'Design and build of shop, product and checkout pages.', 'cliezoo' ),
					__( 'Weeks 6–7', 'cliezoo' ) => __( 'Product import, payments, test orders.', 'cliezoo' ),
					__( 'Week 8', 'cliezoo' )    => __( 'Launch and a handover session for your team.', 'cliezoo' ),
				),
				'timeframe'   => __( 'Eight weeks', 'cliezoo' ),
				'lines'       => array(
					__( 'Shop setup and design', 'cliezoo' ) => false,
					__( 'Payments and shipping', 'cliezoo' ) => false,
					__( 'Product import (up to an agreed number)', 'cliezoo' ) => false,
					__( 'Product photography', 'cliezoo' ) => true,
				),
				'paid'        => $third,
				'terms'       => $usual,
			),
			'mobile-app'          => array(
				'name'        => __( 'Mobile app', 'cliezoo' ),
				'category'    => 'tech',
				'tags'        => array( 'app', 'development' ),
				'type'        => 'development',
				'description' => __( 'A first version on iOS and Android, built around the one job it has to do well.', 'cliezoo' ),
				'asked'       => __( 'You have an idea that needs to be in people’s pockets. You want a first version in front of real users soon, rather than a long build of features nobody has asked for yet.', 'cliezoo' ),
				'approach'    => __( 'We agree the one thing the first version must do, prototype it, test it with a handful of your users, then build it properly for both stores. Everything else waits for what those users say.', 'cliezoo' ),
				'phases'      => array(
					__( 'Weeks 1–2', 'cliezoo' )  => __( 'Scope, user journeys and a clickable prototype.', 'cliezoo' ),
					__( 'Week 3', 'cliezoo' )     => __( 'Testing the prototype with five of your users.', 'cliezoo' ),
					__( 'Weeks 4–11', 'cliezoo' ) => __( 'Build in two-week stages, each one shown to you.', 'cliezoo' ),
					__( 'Week 12', 'cliezoo' )    => __( 'Store submission and launch.', 'cliezoo' ),
				),
				'timeframe'   => __( 'Twelve weeks', 'cliezoo' ),
				'lines'       => array(
					__( 'Discovery and prototype', 'cliezoo' ) => false,
					__( 'Design', 'cliezoo' ) => false,
					__( 'Development, iOS and Android', 'cliezoo' ) => false,
					__( 'Three months of support after launch', 'cliezoo' ) => true,
				),
				'paid'        => $third,
				'terms'       => $usual,
			),
			'seo-campaign'        => array(
				'name'        => __( 'Search optimisation', 'cliezoo' ),
				'category'    => 'marketing',
				'tags'        => array( 'seo', 'search' ),
				'type'        => 'marketing',
				'description' => __( 'Fix what stops search engines reading the site, then earn the places that matter.', 'cliezoo' ),
				'asked'       => __( 'People search for what you sell and find other businesses first. You want to be found for the searches that turn into customers, not just for your own name.', 'cliezoo' ),
				'approach'    => __( 'We fix the technical problems first, because nothing else counts until they are gone. Then we improve the pages that already nearly rank, and write the ones that are missing. You get a plain report every month of what moved and why.', 'cliezoo' ),
				'phases'      => array(
					__( 'Month 1', 'cliezoo' )    => __( 'Audit, technical fixes and the list of searches to win.', 'cliezoo' ),
					__( 'Months 2–3', 'cliezoo' ) => __( 'Page improvements and new pages where the gaps are.', 'cliezoo' ),
					__( 'Months 4–6', 'cliezoo' ) => __( 'Links from places your customers read, monthly reports.', 'cliezoo' ),
				),
				'timeframe'   => __( 'Six months', 'cliezoo' ),
				'lines'       => array(
					__( 'Audit and technical fixes', 'cliezoo' ) => false,
					__( 'Monthly optimisation', 'cliezoo' ) => false,
					__( 'Articles, per piece', 'cliezoo' ) => true,
				),
				'paid'        => $month,
				'terms'       => __( "Search results take months to move and nobody can promise a position; anybody who does is guessing. What we promise is the work in this proposal, done well, and an honest report of what it did.\n\nWe invoice monthly, payable within thirty days. After the first three months either of us can end this with a month's notice.", 'cliezoo' ),
			),
			'paid-ads'            => array(
				'name'        => __( 'Paid advertising management', 'cliezoo' ),
				'category'    => 'marketing',
				'tags'        => array( 'ppc', 'ads' ),
				'type'        => 'marketing',
				'description' => __( 'Search and social ads run against a cost per enquiry you agree up front.', 'cliezoo' ),
				'asked'       => __( 'You are spending on ads and cannot tell which of it brings in customers. You want spend that is accounted for, and to stop paying for clicks that never turn into anything.', 'cliezoo' ),
				'approach'    => __( 'We set up tracking so every enquiry is traced to the ad that brought it, cut what does not pay its way, and move the budget to what does. You see the cost per enquiry every week.', 'cliezoo' ),
				'phases'      => array(
					__( 'Week 1', 'cliezoo' )    => __( 'Tracking, account audit and a target cost per enquiry.', 'cliezoo' ),
					__( 'Weeks 2–4', 'cliezoo' ) => __( 'New campaigns and ads, tested against each other.', 'cliezoo' ),
					__( 'Ongoing', 'cliezoo' )   => __( 'Weekly adjustments and a monthly review call.', 'cliezoo' ),
				),
				'timeframe'   => __( 'Three months, then monthly', 'cliezoo' ),
				'lines'       => array(
					__( 'Setup and tracking', 'cliezoo' ) => false,
					__( 'Monthly management fee', 'cliezoo' ) => false,
				),
				'paid'        => $month,
				'terms'       => __( "The advertising budget itself is paid by you directly to the platforms and is not part of our fee. We never spend beyond the budget you set.\n\nWe invoice our fee monthly, payable within thirty days. Either of us can end this with a month's notice after the first three months.", 'cliezoo' ),
			),
			'social-media'        => array(
				'name'        => __( 'Social media management', 'cliezoo' ),
				'category'    => 'marketing',
				'tags'        => array( 'social', 'content' ),
				'type'        => 'marketing',
				'description' => __( 'A month’s posts planned, made and published, with replies handled.', 'cliezoo' ),
				'asked'       => __( 'Your accounts go quiet whenever you are busy, which is always. You want a steady presence that sounds like you, without having to think about it every day.', 'cliezoo' ),
				'approach'    => __( 'Each month we agree a plan with you, make the posts, send them for your approval a week ahead, publish them, and answer comments in your voice within working hours.', 'cliezoo' ),
				'phases'      => array(
					__( 'Week 1', 'cliezoo' )  => __( 'Your voice, what to say and what never to say, written down.', 'cliezoo' ),
					__( 'Week 2', 'cliezoo' )  => __( 'The first month’s plan and posts, for approval.', 'cliezoo' ),
					__( 'Monthly', 'cliezoo' ) => __( 'Plan, posts, publishing, replies, and a short report.', 'cliezoo' ),
				),
				'timeframe'   => __( 'Monthly, from the first plan', 'cliezoo' ),
				'lines'       => array(
					__( 'Monthly management, agreed number of posts', 'cliezoo' ) => false,
					__( 'Short videos, per piece', 'cliezoo' ) => true,
				),
				'paid'        => $month,
				'terms'       => __( "Nothing is published without your approval. Posts you have not answered on within three working days are held, not sent.\n\nWe invoice monthly, payable within thirty days. Either of us can end this with a month's notice.", 'cliezoo' ),
			),
			'content-writing'     => array(
				'name'        => __( 'Content writing', 'cliezoo' ),
				'category'    => 'marketing',
				'tags'        => array( 'copy', 'content' ),
				'type'        => 'marketing',
				'description' => __( 'Articles, guides and page copy, researched and written for the people who read them.', 'cliezoo' ),
				'asked'       => __( 'You know your subject but not when to write it down. You want articles your customers actually read, published regularly, that answer the questions they ask you anyway.', 'cliezoo' ),
				'approach'    => __( 'We collect the questions customers ask, agree a list of pieces with you, interview you briefly for each, and write. Every piece comes to you for one round of changes before it is final.', 'cliezoo' ),
				'phases'      => array(
					__( 'Week 1', 'cliezoo' )  => __( 'Topic list and a sample piece.', 'cliezoo' ),
					__( 'Ongoing', 'cliezoo' ) => __( 'The agreed number of pieces each month.', 'cliezoo' ),
				),
				'timeframe'   => __( 'First piece within two weeks', 'cliezoo' ),
				'lines'       => array(
					__( 'Articles, per piece', 'cliezoo' ) => false,
					__( 'Images for each piece', 'cliezoo' ) => true,
				),
				'paid'        => $month,
				'terms'       => $usual,
			),
			'video-production'    => array(
				'name'        => __( 'Video production', 'cliezoo' ),
				'category'    => 'creative',
				'tags'        => array( 'video', 'film' ),
				'type'        => 'branding',
				'description' => __( 'From script to final cut, with the shoot planned so the day runs to time.', 'cliezoo' ),
				'asked'       => __( 'You need a film that explains what you do in the time people will actually watch, and versions of it cut for wherever it will be shown.', 'cliezoo' ),
				'approach'    => __( 'We write the script and a shot list with you before anybody books a camera, shoot in one planned day, and edit with two rounds of changes. You get versions for each place it will be shown.', 'cliezoo' ),
				'phases'      => array(
					__( 'Weeks 1–2', 'cliezoo' ) => __( 'Script, shot list, locations and people booked.', 'cliezoo' ),
					__( 'Week 3', 'cliezoo' )    => __( 'The shoot.', 'cliezoo' ),
					__( 'Weeks 4–5', 'cliezoo' ) => __( 'Edit, music, captions, two rounds of changes.', 'cliezoo' ),
				),
				'timeframe'   => __( 'Five weeks', 'cliezoo' ),
				'lines'       => array(
					__( 'Pre-production and script', 'cliezoo' ) => false,
					__( 'Shoot day with crew and kit', 'cliezoo' ) => false,
					__( 'Edit and finishing', 'cliezoo' ) => false,
					__( 'Extra cuts for social', 'cliezoo' ) => true,
				),
				'paid'        => $half,
				'terms'       => __( "Licensed music and stock footage are bought in your name for the uses listed here. A day lost to weather or a cancelled location is moved, not charged twice.\n\nThe film is yours once paid for; the raw footage is kept for a year and is yours on request.\n\nInvoices are payable within thirty days.", 'cliezoo' ),
			),
			'photography'         => array(
				'name'        => __( 'Photography', 'cliezoo' ),
				'category'    => 'creative',
				'tags'        => array( 'photography' ),
				'type'        => 'other',
				'description' => __( 'A planned shoot and edited pictures, licensed for the uses you need.', 'cliezoo' ),
				'asked'       => __( 'You need pictures that look like your business on a good day: your people, your place and what you make, ready for the site, print and social.', 'cliezoo' ),
				'approach'    => __( 'We agree a shot list with you, shoot on the day, and send a gallery to choose from. The chosen pictures are edited and delivered in the sizes you need.', 'cliezoo' ),
				'phases'      => array(
					__( 'Before', 'cliezoo' )          => __( 'Shot list and the day planned to the hour.', 'cliezoo' ),
					__( 'The day', 'cliezoo' )         => __( 'The shoot.', 'cliezoo' ),
					__( 'Within ten days', 'cliezoo' ) => __( 'Gallery, your choices, edited pictures.', 'cliezoo' ),
				),
				'timeframe'   => __( 'Pictures within ten working days of the shoot', 'cliezoo' ),
				'lines'       => array(
					__( 'Shoot, half day or full day', 'cliezoo' ) => false,
					__( 'Editing, agreed number of pictures', 'cliezoo' ) => false,
					__( 'Extra edited pictures', 'cliezoo' ) => true,
				),
				'paid'        => $half,
				'terms'       => __( "The pictures are licensed to you for your own business use for as long as you like; reselling them or using them for another business needs our agreement.\n\nA booking moved more than a week ahead costs nothing. Inside a week, half the shoot fee is kept.\n\nInvoices are payable within thirty days.", 'cliezoo' ),
			),
			'ux-research'         => array(
				'name'        => __( 'User research', 'cliezoo' ),
				'category'    => 'tech',
				'tags'        => array( 'ux', 'research' ),
				'type'        => 'consulting',
				'description' => __( 'Watch real people use what you have, and know what to fix first.', 'cliezoo' ),
				'asked'       => __( 'Something is not working — people sign up and leave, or never finish — and opinions in the office differ about why.', 'cliezoo' ),
				'approach'    => __( 'We talk to and watch eight to ten of your real users doing the things that matter, then give you a short, ranked list of what gets in their way, with the recordings to show why.', 'cliezoo' ),
				'phases'      => array(
					__( 'Week 1', 'cliezoo' )    => __( 'Questions to answer, people recruited.', 'cliezoo' ),
					__( 'Weeks 2–3', 'cliezoo' ) => __( 'Sessions with users.', 'cliezoo' ),
					__( 'Week 4', 'cliezoo' )    => __( 'Findings, ranked, and a walkthrough with your team.', 'cliezoo' ),
				),
				'timeframe'   => __( 'Four weeks', 'cliezoo' ),
				'lines'       => array(
					__( 'Research plan and recruiting', 'cliezoo' ) => false,
					__( 'Sessions and analysis', 'cliezoo' )        => false,
					__( 'Payments to participants', 'cliezoo' )     => false,
				),
				'paid'        => $half,
				'terms'       => $usual,
			),
			'website-care'        => array(
				'name'        => __( 'Website care plan', 'cliezoo' ),
				'category'    => 'tech',
				'tags'        => array( 'maintenance', 'web' ),
				'type'        => 'retainer',
				'description' => __( 'Updates, backups, monitoring and small changes, every month.', 'cliezoo' ),
				'asked'       => __( 'Your site works, and you would like it to keep working: kept up to date, backed up, watched, and somebody to ask when a small change is needed.', 'cliezoo' ),
				'approach'    => __( 'We take a full backup before anything changes, apply updates each month, watch the site around the clock, and keep a set number of hours for small changes you ask for.', 'cliezoo' ),
				'phases'      => array(
					__( 'Week 1', 'cliezoo' )  => __( 'A health check and everything brought up to date.', 'cliezoo' ),
					__( 'Monthly', 'cliezoo' ) => __( 'Updates, backups, monitoring and a short report.', 'cliezoo' ),
				),
				'timeframe'   => __( 'Monthly', 'cliezoo' ),
				'lines'       => array(
					__( 'Care plan, monthly', 'cliezoo' ) => false,
					__( 'Extra hours beyond the plan', 'cliezoo' ) => true,
				),
				'paid'        => $month,
				'terms'       => __( "We answer within one working day, and within four working hours when the site is down.\n\nUnused hours do not carry over. Larger changes are quoted separately.\n\nWe invoice monthly, payable within thirty days. Either of us can end this with a month's notice.", 'cliezoo' ),
			),
			'hosting-renewal'     => array(
				'name'        => __( 'Hosting and support renewal', 'cliezoo' ),
				'category'    => 'tech',
				'tags'        => array( 'renewal', 'hosting' ),
				'type'        => 'other',
				'description' => __( 'Another year of what is already running, and anything that changes with it.', 'cliezoo' ),
				'asked'       => __( 'Your hosting and support come up for renewal. Before they do, here is what the last year looked like and what the next one costs.', 'cliezoo' ),
				'approach'    => __( 'The service carries on exactly as it is unless you choose otherwise below. Any change in price is shown line by line beside last year’s.', 'cliezoo' ),
				'phases'      => array(
					__( 'On renewal', 'cliezoo' ) => __( 'The new term starts the day the old one ends.', 'cliezoo' ),
				),
				'timeframe'   => __( 'Twelve months', 'cliezoo' ),
				'lines'       => array(
					__( 'Hosting, twelve months', 'cliezoo' ) => false,
					__( 'Support hours, twelve months', 'cliezoo' ) => false,
					__( 'Extra backups kept off-site', 'cliezoo' ) => true,
				),
				'paid'        => array( __( 'On renewal', 'cliezoo' ) => 100 ),
				'terms'       => __( "If you would rather not renew, tell us before the end of the current term and we will hand everything over, files and access included.\n\nThe renewal is invoiced on the start date and payable within thirty days.", 'cliezoo' ),
			),
			'marketing-retainer'  => array(
				'name'        => __( 'Marketing retainer', 'cliezoo' ),
				'category'    => 'marketing',
				'tags'        => array( 'retainer', 'marketing' ),
				'type'        => 'retainer',
				'description' => __( 'A marketing team by the month: planning, making and measuring.', 'cliezoo' ),
				'asked'       => __( 'You need marketing done every month without hiring for it: a plan, the campaigns that come out of it, and somebody watching what works.', 'cliezoo' ),
				'approach'    => __( 'We agree a quarter’s plan with you, then each month we deliver what it calls for and meet to look at the numbers and decide the next month.', 'cliezoo' ),
				'phases'      => array(
					__( 'Month 1', 'cliezoo' ) => __( 'Audit and the first quarter’s plan.', 'cliezoo' ),
					__( 'Monthly', 'cliezoo' ) => __( 'Campaigns, a report and a planning call.', 'cliezoo' ),
				),
				'timeframe'   => __( 'Three months, then monthly', 'cliezoo' ),
				'lines'       => array(
					__( 'Monthly retainer', 'cliezoo' ) => false,
				),
				'paid'        => $month,
				'terms'       => __( "The month's time is set aside for you and does not roll over. Work beyond it is agreed first.\n\nWe invoice at the start of each month, payable within thirty days. After the first three months either of us can end this with a month's notice.", 'cliezoo' ),
			),
			'pr-campaign'         => array(
				'name'        => __( 'Press and PR campaign', 'cliezoo' ),
				'category'    => 'marketing',
				'tags'        => array( 'pr', 'press' ),
				'type'        => 'marketing',
				'description' => __( 'A story worth telling, told to the journalists who cover it.', 'cliezoo' ),
				'asked'       => __( 'You have news — a launch, a result, a milestone — and you want it covered by the places your customers read, not just posted on your own site.', 'cliezoo' ),
				'approach'    => __( 'We find the angle a journalist will care about, write the release and the pitch, build a list of the people who cover this, and follow up personally.', 'cliezoo' ),
				'phases'      => array(
					__( 'Week 1', 'cliezoo' )    => __( 'Angle, release and media list.', 'cliezoo' ),
					__( 'Weeks 2–4', 'cliezoo' ) => __( 'Pitching, interviews arranged, follow-up.', 'cliezoo' ),
					__( 'Week 5', 'cliezoo' )    => __( 'A report of what ran where.', 'cliezoo' ),
				),
				'timeframe'   => __( 'Five weeks', 'cliezoo' ),
				'lines'       => array(
					__( 'Campaign', 'cliezoo' ) => false,
					__( 'Media training session', 'cliezoo' ) => true,
				),
				'paid'        => $half,
				'terms'       => __( "Coverage is a journalist's decision, so nobody can promise it. We promise the work, done well, and an honest account of the results.\n\nInvoices are payable within thirty days.", 'cliezoo' ),
			),
			'event-planning'      => array(
				'name'        => __( 'Event planning', 'cliezoo' ),
				'category'    => 'events',
				'tags'        => array( 'event', 'venue' ),
				'type'        => 'other',
				'description' => __( 'From venue to the last guest leaving, with one person who knows every detail.', 'cliezoo' ),
				'asked'       => __( 'You are holding an event and want it to run without you spending the day solving problems: the right venue, the suppliers booked, and a plan for the day.', 'cliezoo' ),
				'approach'    => __( 'We find and book the venue and suppliers inside your budget, keep one running plan everybody works from, and run the day ourselves so you can host.', 'cliezoo' ),
				'phases'      => array(
					__( 'First month', 'cliezoo' ) => __( 'Budget, venue and key suppliers booked.', 'cliezoo' ),
					__( 'Until the week before', 'cliezoo' ) => __( 'Guests, running order, details confirmed.', 'cliezoo' ),
					__( 'On the day', 'cliezoo' )  => __( 'We run it.', 'cliezoo' ),
				),
				'timeframe'   => __( 'From booking to the day itself', 'cliezoo' ),
				'lines'       => array(
					__( 'Planning and management fee', 'cliezoo' ) => false,
					__( 'On-the-day team', 'cliezoo' ) => false,
					__( 'Suppliers, passed on at cost', 'cliezoo' ) => false,
				),
				'paid'        => array(
					__( 'On booking', 'cliezoo' )      => 40,
					__( 'Six weeks before the event', 'cliezoo' ) => 40,
					__( 'After the event', 'cliezoo' ) => 20,
				),
				'terms'       => __( "Suppliers' deposits are paid on your behalf and are refundable only as far as their own terms allow, which we show you before booking.\n\nCancelling more than ninety days ahead costs only what has been spent; after that, our fee for the work done.", 'cliezoo' ),
			),
			'wedding-photography' => array(
				'name'        => __( 'Wedding photography', 'cliezoo' ),
				'category'    => 'events',
				'tags'        => array( 'wedding', 'photography' ),
				'type'        => 'other',
				'description' => __( 'The whole day, quietly covered, and an album you will open again.', 'cliezoo' ),
				'asked'       => __( 'You want the day remembered as it felt, without a photographer running it, and the pictures in your hands soon after.', 'cliezoo' ),
				'approach'    => __( 'We meet beforehand to plan the day and the group pictures, cover it from the morning to the first dance, and deliver an edited gallery within six weeks.', 'cliezoo' ),
				'phases'      => array(
					__( 'A month before', 'cliezoo' )   => __( 'A planning call and the list of group pictures.', 'cliezoo' ),
					__( 'The day', 'cliezoo' )          => __( 'Coverage as agreed.', 'cliezoo' ),
					__( 'Within six weeks', 'cliezoo' ) => __( 'The gallery, and the album if chosen.', 'cliezoo' ),
				),
				'timeframe'   => __( 'Gallery within six weeks', 'cliezoo' ),
				'lines'       => array(
					__( 'Full-day coverage', 'cliezoo' )   => false,
					__( 'Second photographer', 'cliezoo' ) => true,
					__( 'Printed album', 'cliezoo' )       => true,
				),
				'paid'        => array(
					__( 'To hold the date', 'cliezoo' ) => 30,
					__( 'A month before', 'cliezoo' )   => 70,
				),
				'terms'       => __( "The date is held only once the first payment arrives, and that payment is not refundable because the date cannot be offered to anybody else.\n\nIf the date moves, we carry everything over to the new one if we are free.", 'cliezoo' ),
			),
			'interior-design'     => array(
				'name'        => __( 'Interior design', 'cliezoo' ),
				'category'    => 'trade',
				'tags'        => array( 'interiors', 'design' ),
				'type'        => 'other',
				'description' => __( 'A room or a home designed, specified and seen through to the last cushion.', 'cliezoo' ),
				'asked'       => __( 'You want the space to work for how you live and look like you, and somebody to make the hundreds of decisions that takes.', 'cliezoo' ),
				'approach'    => __( 'We measure and listen, present a design with boards and a costed list, and once you approve it we order, coordinate trades and dress the room.', 'cliezoo' ),
				'phases'      => array(
					__( 'Weeks 1–2', 'cliezoo' ) => __( 'Survey, brief and budget.', 'cliezoo' ),
					__( 'Weeks 3–5', 'cliezoo' ) => __( 'Design and a costed specification.', 'cliezoo' ),
					__( 'Then', 'cliezoo' )      => __( 'Ordering, trades and installation.', 'cliezoo' ),
				),
				'timeframe'   => __( 'Design in five weeks; installation as suppliers allow', 'cliezoo' ),
				'lines'       => array(
					__( 'Design fee', 'cliezoo' ) => false,
					__( 'Project management during installation', 'cliezoo' ) => false,
					__( 'Furniture and finishes, at cost', 'cliezoo' ) => false,
				),
				'paid'        => $half,
				'terms'       => __( "Furniture and finishes are ordered only with your written approval and paid in advance. Lead times are the suppliers' and we tell you the moment they move.\n\nInvoices are payable within fourteen days.", 'cliezoo' ),
			),
			'landscaping'         => array(
				'name'        => __( 'Garden landscaping', 'cliezoo' ),
				'category'    => 'trade',
				'tags'        => array( 'garden', 'onsite' ),
				'type'        => 'other',
				'description' => __( 'A garden designed, built and planted, with what it takes to keep it.', 'cliezoo' ),
				'asked'       => __( 'You want a garden you use, not one you apologise for: somewhere to sit, planting that suits the light, and less work to keep it.', 'cliezoo' ),
				'approach'    => __( 'We survey the plot, draw a plan you approve, then build hard landscaping before planting in the right season. You get a care sheet for the first year.', 'cliezoo' ),
				'phases'      => array(
					__( 'Week 1', 'cliezoo' )    => __( 'Survey and a drawn plan.', 'cliezoo' ),
					__( 'Weeks 2–5', 'cliezoo' ) => __( 'Clearing, paths, walls and paving.', 'cliezoo' ),
					__( 'Week 6', 'cliezoo' )    => __( 'Planting and a walk round.', 'cliezoo' ),
				),
				'timeframe'   => __( 'Six weeks on site, weather allowing', 'cliezoo' ),
				'lines'       => array(
					__( 'Design', 'cliezoo' )   => false,
					__( 'Hard landscaping, labour and materials', 'cliezoo' ) => false,
					__( 'Planting', 'cliezoo' ) => false,
					__( 'Seasonal maintenance visits', 'cliezoo' ) => true,
				),
				'paid'        => $third,
				'terms'       => __( "Days lost to weather move the dates, not the price. Plants that fail in the first year through no fault of care are replaced free.\n\nInvoices are payable within fourteen days.", 'cliezoo' ),
			),
			'renovation'          => array(
				'name'        => __( 'Renovation', 'cliezoo' ),
				'category'    => 'trade',
				'tags'        => array( 'building', 'onsite' ),
				'type'        => 'other',
				'description' => __( 'Building work priced line by line, with a plan for surprises.', 'cliezoo' ),
				'asked'       => __( 'You want the work done properly, to a price you can rely on, by people who turn up when they say.', 'cliezoo' ),
				'approach'    => __( 'Every line of the work is priced below. Anything we find once walls are open is shown to you with a price before we do it, never added afterwards.', 'cliezoo' ),
				'phases'      => array(
					__( 'Week 1', 'cliezoo' )    => __( 'Site set up, protection, strip out.', 'cliezoo' ),
					__( 'Weeks 2–6', 'cliezoo' ) => __( 'Structural work, first fix, plastering.', 'cliezoo' ),
					__( 'Weeks 7–8', 'cliezoo' ) => __( 'Second fix, finishes and snagging.', 'cliezoo' ),
				),
				'timeframe'   => __( 'Eight weeks on site', 'cliezoo' ),
				'lines'       => array(
					__( 'Preparation and strip out', 'cliezoo' ) => false,
					__( 'Building work', 'cliezoo' )       => false,
					__( 'Finishes', 'cliezoo' )            => false,
					__( 'Skip hire and waste', 'cliezoo' ) => false,
				),
				'paid'        => array(
					__( 'On starting', 'cliezoo' )   => 20,
					__( 'At each stage', 'cliezoo' ) => 60,
					__( 'On completion and snagging', 'cliezoo' ) => 20,
				),
				'terms'       => __( "Extra work is agreed in writing, with its price, before it starts.\n\nWe hold public liability insurance and leave the site safe and tidy every evening.\n\nWorkmanship is guaranteed for twelve months from completion.", 'cliezoo' ),
			),
			'electrical'          => array(
				'name'        => __( 'Electrical installation', 'cliezoo' ),
				'category'    => 'trade',
				'tags'        => array( 'electrical', 'onsite' ),
				'type'        => 'other',
				'description' => __( 'Wiring, fittings and the certificate at the end.', 'cliezoo' ),
				'asked'       => __( 'You need electrical work done safely and signed off, with as little disruption to the building as possible.', 'cliezoo' ),
				'approach'    => __( 'We survey first, isolate only the circuits we need, do the work to the current regulations, test it, and leave you the certificate.', 'cliezoo' ),
				'phases'      => array(
					__( 'Day 1', 'cliezoo' )          => __( 'Survey and isolation.', 'cliezoo' ),
					__( 'Following days', 'cliezoo' ) => __( 'Installation.', 'cliezoo' ),
					__( 'Last day', 'cliezoo' )       => __( 'Testing and certification.', 'cliezoo' ),
				),
				'timeframe'   => __( 'Days on site as agreed', 'cliezoo' ),
				'lines'       => array(
					__( 'Labour', 'cliezoo' )    => false,
					__( 'Materials', 'cliezoo' ) => false,
					__( 'Testing and certificate', 'cliezoo' ) => false,
				),
				'paid'        => array( __( 'On completion', 'cliezoo' ) => 100 ),
				'terms'       => __( "Faults found in existing wiring are reported to you with a price before any extra work.\n\nPayment is due on completion.", 'cliezoo' ),
			),
			'plumbing'            => array(
				'name'        => __( 'Plumbing and heating', 'cliezoo' ),
				'category'    => 'trade',
				'tags'        => array( 'plumbing', 'heating' ),
				'type'        => 'other',
				'description' => __( 'A new bathroom, boiler or heating system, fitted and commissioned.', 'cliezoo' ),
				'asked'       => __( 'You need it fitted properly, the water off for as short a time as possible, and paperwork for the warranty.', 'cliezoo' ),
				'approach'    => __( 'We confirm every item and its position with you before starting, fit and test it, register the warranty, and show you how it works.', 'cliezoo' ),
				'phases'      => array(
					__( 'Before', 'cliezoo' )   => __( 'Items and positions confirmed.', 'cliezoo' ),
					__( 'On site', 'cliezoo' )  => __( 'Removal, fitting and testing.', 'cliezoo' ),
					__( 'Handover', 'cliezoo' ) => __( 'Commissioning and warranty registered.', 'cliezoo' ),
				),
				'timeframe'   => __( 'Days on site as agreed', 'cliezoo' ),
				'lines'       => array(
					__( 'Labour', 'cliezoo' )             => false,
					__( 'Parts and fittings', 'cliezoo' ) => false,
					__( 'Disposal of old fittings', 'cliezoo' ) => false,
				),
				'paid'        => array(
					__( 'For parts, on ordering', 'cliezoo' ) => 40,
					__( 'On completion', 'cliezoo' ) => 60,
				),
				'terms'       => __( "Parts are ordered once the first payment arrives. Workmanship is guaranteed for twelve months, parts for their maker's warranty.\n\nPayment is due on completion.", 'cliezoo' ),
			),
			'cleaning'            => array(
				'name'        => __( 'Commercial cleaning', 'cliezoo' ),
				'category'    => 'trade',
				'tags'        => array( 'cleaning', 'recurring' ),
				'type'        => 'other',
				'description' => __( 'Regular cleaning to a written checklist, checked and adjusted.', 'cliezoo' ),
				'asked'       => __( 'You want premises clean every day without chasing anybody, to a standard you have agreed rather than hoped for.', 'cliezoo' ),
				'approach'    => __( 'We walk the site with you, agree a written checklist and the times, and check our own work every week. Anything missed is put right the next working day.', 'cliezoo' ),
				'phases'      => array(
					__( 'Week 1', 'cliezoo' )  => __( 'Walk round, checklist and a deep clean to start.', 'cliezoo' ),
					__( 'Ongoing', 'cliezoo' ) => __( 'Cleans as scheduled, a monthly check-in.', 'cliezoo' ),
				),
				'timeframe'   => __( 'From the agreed start date', 'cliezoo' ),
				'lines'       => array(
					__( 'Regular cleaning, monthly', 'cliezoo' ) => false,
					__( 'Initial deep clean', 'cliezoo' ) => false,
					__( 'Window cleaning', 'cliezoo' )    => true,
				),
				'paid'        => $month,
				'terms'       => __( "Cleaning products and equipment are ours. Keys and alarm codes are held securely and returned when this ends.\n\nWe invoice monthly, payable within thirty days. Either of us can end this with a month's notice.", 'cliezoo' ),
			),
			'it-support'          => array(
				'name'        => __( 'Managed IT support', 'cliezoo' ),
				'category'    => 'tech',
				'tags'        => array( 'it', 'support' ),
				'type'        => 'retainer',
				'description' => __( 'Help desk, devices, backups and security, for a fixed monthly fee per person.', 'cliezoo' ),
				'asked'       => __( 'Computers, email and the network should just work. When they do not, you want somebody who answers, and you want to know your data is backed up.', 'cliezoo' ),
				'approach'    => __( 'We take stock of every device and account, secure and back them up, then look after them for a fixed fee per person, with a help desk your team can call.', 'cliezoo' ),
				'phases'      => array(
					__( 'Month 1', 'cliezoo' ) => __( 'Audit, security fixes and backups set up.', 'cliezoo' ),
					__( 'Monthly', 'cliezoo' ) => __( 'Help desk, updates, monitoring and a report.', 'cliezoo' ),
				),
				'timeframe'   => __( 'Monthly, from onboarding', 'cliezoo' ),
				'lines'       => array(
					__( 'Onboarding', 'cliezoo' )         => false,
					__( 'Support, per person per month', 'cliezoo' ) => false,
					__( 'Out-of-hours cover', 'cliezoo' ) => true,
				),
				'paid'        => $month,
				'terms'       => __( "We answer help-desk requests within two working hours and fix what we can remotely. Hardware and licences are passed on at cost.\n\nWe invoice monthly, payable within thirty days. Either of us can end this with three months' notice, and we hand over every password and record.", 'cliezoo' ),
			),
			'bookkeeping'         => array(
				'name'        => __( 'Bookkeeping', 'cliezoo' ),
				'category'    => 'professional',
				'tags'        => array( 'accounts', 'monthly' ),
				'type'        => 'retainer',
				'description' => __( 'Books kept up to date every month, and returns filed on time.', 'cliezoo' ),
				'asked'       => __( 'You would rather run the business than reconcile it, and you want to know where the money is without waiting for the year end.', 'cliezoo' ),
				'approach'    => __( 'We connect to your bank and accounting system, reconcile every month, file the returns you are due, and send a one-page summary of how the month went.', 'cliezoo' ),
				'phases'      => array(
					__( 'Month 1', 'cliezoo' ) => __( 'Access set up and the books brought up to date.', 'cliezoo' ),
					__( 'Monthly', 'cliezoo' ) => __( 'Reconciliation, returns and a summary.', 'cliezoo' ),
				),
				'timeframe'   => __( 'Monthly', 'cliezoo' ),
				'lines'       => array(
					__( 'Catch-up work', 'cliezoo' )       => true,
					__( 'Monthly bookkeeping', 'cliezoo' ) => false,
					__( 'Payroll, per person', 'cliezoo' ) => true,
				),
				'paid'        => $month,
				'terms'       => __( "We need receipts and statements by the fifth working day of each month to meet the deadlines. Penalties caused by information arriving late are not ours.\n\nWe invoice monthly, payable within thirty days. Either of us can end this with a month's notice.", 'cliezoo' ),
			),
			'strategy-consulting' => array(
				'name'        => __( 'Strategy engagement', 'cliezoo' ),
				'category'    => 'consulting',
				'tags'        => array( 'strategy', 'advisory' ),
				'type'        => 'consulting',
				'description' => __( 'A clear answer to one important question, and a plan to act on it.', 'cliezoo' ),
				'asked'       => __( 'You face a decision that matters — where to grow, what to stop, how to price — and you want it made on evidence rather than the loudest opinion in the room.', 'cliezoo' ),
				'approach'    => __( 'We agree the question precisely, gather what your numbers, customers and market say, test the options with your leadership, and finish with a recommendation and a ninety-day plan.', 'cliezoo' ),
				'phases'      => array(
					__( 'Weeks 1–2', 'cliezoo' ) => __( 'The question agreed; interviews and data.', 'cliezoo' ),
					__( 'Weeks 3–4', 'cliezoo' ) => __( 'Options tested in a workshop.', 'cliezoo' ),
					__( 'Week 5', 'cliezoo' )    => __( 'Recommendation and a ninety-day plan.', 'cliezoo' ),
				),
				'timeframe'   => __( 'Five weeks', 'cliezoo' ),
				'lines'       => array(
					__( 'Engagement fee', 'cliezoo' ) => false,
					__( 'Follow-up sessions during the ninety days', 'cliezoo' ) => true,
				),
				'paid'        => $half,
				'terms'       => $usual,
			),
			'coaching'            => array(
				'name'        => __( 'Coaching programme', 'cliezoo' ),
				'category'    => 'professional',
				'tags'        => array( 'coaching' ),
				'type'        => 'consulting',
				'description' => __( 'A set number of sessions towards goals agreed at the start.', 'cliezoo' ),
				'asked'       => __( 'You want to make a change and keep making it, with somebody alongside who asks the right questions and holds you to what you said.', 'cliezoo' ),
				'approach'    => __( 'We agree three goals in the first session, meet every two weeks, and review progress against them halfway and at the end.', 'cliezoo' ),
				'phases'      => array(
					__( 'Session 1', 'cliezoo' )       => __( 'Goals agreed.', 'cliezoo' ),
					__( 'Every two weeks', 'cliezoo' ) => __( 'Sessions, with notes after each.', 'cliezoo' ),
					__( 'Halfway and end', 'cliezoo' ) => __( 'Reviews against the goals.', 'cliezoo' ),
				),
				'timeframe'   => __( 'Twelve sessions over six months', 'cliezoo' ),
				'lines'       => array(
					__( 'Programme of twelve sessions', 'cliezoo' ) => false,
				),
				'paid'        => $half,
				'terms'       => __( "What is said in sessions stays between us. A session moved with a day's notice is rearranged; without it, it counts as used.\n\nInvoices are payable within fourteen days.", 'cliezoo' ),
			),
			'training-workshop'   => array(
				'name'        => __( 'Training workshop', 'cliezoo' ),
				'category'    => 'professional',
				'tags'        => array( 'training', 'workshop' ),
				'type'        => 'consulting',
				'description' => __( 'A day that leaves your team able to do something they could not before.', 'cliezoo' ),
				'asked'       => __( 'Your team needs a skill, not a lecture: something they can use at their desks the following morning.', 'cliezoo' ),
				'approach'    => __( 'We find out where the team is before the day, build the workshop around their own work, and send everybody away with the materials and a short exercise to keep it up.', 'cliezoo' ),
				'phases'      => array(
					__( 'Two weeks before', 'cliezoo' ) => __( 'A short questionnaire for the team.', 'cliezoo' ),
					__( 'The day', 'cliezoo' )          => __( 'The workshop.', 'cliezoo' ),
					__( 'A month after', 'cliezoo' )    => __( 'A follow-up call.', 'cliezoo' ),
				),
				'timeframe'   => __( 'One day, up to twelve people', 'cliezoo' ),
				'lines'       => array(
					__( 'Workshop, one day', 'cliezoo' ) => false,
					__( 'Travel', 'cliezoo' )            => true,
				),
				'paid'        => array( __( 'After the workshop', 'cliezoo' ) => 100 ),
				'terms'       => __( "Moving the date more than two weeks ahead costs nothing; later than that, half the fee is kept.\n\nThe materials are yours to use inside your organisation.", 'cliezoo' ),
			),
			'translation'         => array(
				'name'        => __( 'Translation and localisation', 'cliezoo' ),
				'category'    => 'professional',
				'tags'        => array( 'translation', 'language' ),
				'type'        => 'other',
				'description' => __( 'Your words in another language, as a native speaker would write them.', 'cliezoo' ),
				'asked'       => __( 'You need your material to read naturally to people in another language — not translated word for word, but written for them.', 'cliezoo' ),
				'approach'    => __( 'A native translator writes it, a second checks it, and we keep a glossary of your terms so every later piece says things the same way.', 'cliezoo' ),
				'phases'      => array(
					__( 'Day 1', 'cliezoo' ) => __( 'Glossary of your terms agreed.', 'cliezoo' ),
					__( 'Then', 'cliezoo' )  => __( 'Translation, review and delivery.', 'cliezoo' ),
				),
				'timeframe'   => __( 'About two thousand words a working day', 'cliezoo' ),
				'lines'       => array(
					__( 'Translation, per thousand words', 'cliezoo' ) => false,
					__( 'Second review', 'cliezoo' ) => false,
					__( 'Typesetting in the new language', 'cliezoo' ) => true,
				),
				'paid'        => array( __( 'On delivery', 'cliezoo' ) => 100 ),
				'terms'       => $usual,
			),
		);

		$out = array();
		foreach ( $specs as $key => $spec ) {
			$out[ 'library-' . $key ] = self::proposal( $spec );
		}
		return $out;
	}

	/**
	 * The contracts.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function contracts(): array {
		$monthly   = __( 'We invoice at the start of each month, payable within thirty days. Late payments may carry interest at the rate the law allows.', 'cliezoo' );
		$staged    = __( 'We invoice in the stages set out in the proposal this agreement goes with, each payable within thirty days. Work pauses on an overdue invoice.', 'cliezoo' );
		$on_notice = __( "Either of us can end this agreement with thirty days' notice in writing. Work done up to the end is payable, and we hand over everything that is yours.", 'cliezoo' );
		$project   = __( 'This agreement ends when the work is delivered and paid for. Either of us can end it sooner if the other seriously breaks it and does not put it right within fourteen days of being told. Work done until then is payable.', 'cliezoo' );

		$specs = array(
			'services-agreement'    => array(
				'name'        => __( 'Services agreement', 'cliezoo' ),
				'category'    => 'agency',
				'tags'        => array( 'general', 'services' ),
				'type'        => 'services',
				'description' => __( 'The general terms any piece of work can sit under, with the details in a proposal.', 'cliezoo' ),
				'work'        => __( 'We provide the services described in the proposal or statement of work that refers to this agreement. Where the two disagree, the proposal wins for what the work is, and this agreement wins for everything else.', 'cliezoo' ),
				'clauses'     => self::usual_clauses( $staged, $on_notice ),
				'fee'         => '',
			),
			'web-design-contract'   => array(
				'name'        => __( 'Website design and build contract', 'cliezoo' ),
				'category'    => 'agency',
				'tags'        => array( 'web', 'design' ),
				'type'        => 'project',
				'description' => __( 'Who provides what, rounds of changes, launch and the handover of access.', 'cliezoo' ),
				'work'        => __( "We design and build the website described in the proposal. You provide the content, logins and approvals it lists, on the dates it lists.\n\nEach design stage includes two rounds of changes. Changes after a stage is approved are quoted.", 'cliezoo' ),
				'clauses'     => array_merge(
					array(
						__( 'Launch and handover', 'cliezoo' ) => __( 'Once the site is live and paid for, we hand over every login, the hosting account and the code. Thirty days of fixes for anything that does not work as approved are included.', 'cliezoo' ),
					),
					self::usual_clauses( $staged, $project )
				),
				'fee'         => __( 'Website design and build', 'cliezoo' ),
			),
			'nda'                   => array(
				'name'        => __( 'Non-disclosure agreement', 'cliezoo' ),
				'category'    => 'professional',
				'tags'        => array( 'nda', 'confidential' ),
				'type'        => 'nda',
				'description' => __( 'Both sides keep what they share private, before any work is agreed.', 'cliezoo' ),
				'work'        => __( 'We are talking about working together and will share information to do so. This agreement covers that information whether or not we go on to work together.', 'cliezoo' ),
				'clauses'     => array(
					__( 'What is private', 'cliezoo' ) => __( 'Anything either of us shares that is marked private, or that a reasonable person would understand to be private: plans, prices, customers, designs, code and finances.', 'cliezoo' ),
					__( 'What it is not', 'cliezoo' )  => __( 'Information that was already public, that the other already had, that came from somebody free to share it, or that the law requires to be disclosed.', 'cliezoo' ),
					__( 'Using it', 'cliezoo' )        => __( 'Each of us uses the other’s information only to discuss and do the work, shares it only with people who need it and are bound to keep it private, and returns or deletes it when asked.', 'cliezoo' ),
					__( 'How long', 'cliezoo' )        => __( 'This lasts three years from the date it is signed, and for trade secrets for as long as they remain secret.', 'cliezoo' ),
				),
				'fee'         => '',
			),
			'subcontractor'         => array(
				'name'        => __( 'Freelancer and subcontractor agreement', 'cliezoo' ),
				'category'    => 'agency',
				'tags'        => array( 'freelance', 'subcontract' ),
				'type'        => 'subcontract',
				'description' => __( 'For bringing a freelancer onto client work: ownership passes through, and so does confidentiality.', 'cliezoo' ),
				'work'        => __( "You do the work set out in each brief we send, as an independent business rather than an employee: you choose how and where you work, use your own equipment, and look after your own tax.\n\nEach brief says what is needed, by when, and for how much.", 'cliezoo' ),
				'clauses'     => array(
					__( 'Paying', 'cliezoo' )        => __( 'Send an invoice when each brief is delivered; we pay within thirty days, whether or not our client has paid us.', 'cliezoo' ),
					__( 'Who owns what', 'cliezoo' ) => __( 'Everything you make under a brief belongs to us once paid for, so that we can pass it to our client. You may show it in your portfolio only once the client has made it public.', 'cliezoo' ),
					__( 'Our clients', 'cliezoo' )   => __( 'For twelve months after the last brief, you will not offer the same kind of work directly to a client you met through us without our agreement.', 'cliezoo' ),
					__( 'Keeping things private', 'cliezoo' ) => __( 'What you learn about us and our clients stays private, during this agreement and after it.', 'cliezoo' ),
					__( 'Ending it', 'cliezoo' )     => $on_notice,
				),
				'fee'         => '',
			),
			'consulting-agreement'  => array(
				'name'        => __( 'Consulting agreement', 'cliezoo' ),
				'category'    => 'consulting',
				'tags'        => array( 'advisory', 'consulting' ),
				'type'        => 'services',
				'description' => __( 'Advice by the day or by the engagement, with what advice is and is not.', 'cliezoo' ),
				'work'        => __( 'We advise you on the matters set out in the proposal. Decisions taken on that advice remain yours, and we are not acting as your lawyer, accountant or regulated adviser unless this says so.', 'cliezoo' ),
				'clauses'     => self::usual_clauses( __( 'We invoice the days worked at the end of each month, payable within thirty days. Expenses agreed in advance are passed on at cost.', 'cliezoo' ), $on_notice ),
				'fee'         => __( 'Consulting, per day', 'cliezoo' ),
			),
			'support-sla'           => array(
				'name'        => __( 'Support and maintenance agreement', 'cliezoo' ),
				'category'    => 'tech',
				'tags'        => array( 'sla', 'maintenance' ),
				'type'        => 'services',
				'description' => __( 'Response times you can hold us to, and what happens when we miss them.', 'cliezoo' ),
				'work'        => __( 'We keep the systems listed in the proposal updated, backed up and monitored, and fix problems reported to us within the times below.', 'cliezoo' ),
				'clauses'     => array_merge(
					array(
						__( 'Response times', 'cliezoo' ) => __( "Down: we start within four working hours.\nBroken but usable: within one working day.\nQuestions and small changes: within three working days.\n\nA month in which we miss a response time more than twice is invoiced at half the monthly fee.", 'cliezoo' ),
					),
					self::usual_clauses( $monthly, __( "Either of us can end this with a month's notice in writing. We then hand over every login, backup and record.", 'cliezoo' ) )
				),
				'fee'         => __( 'Support, monthly', 'cliezoo' ),
			),
			'photography-contract'  => array(
				'name'        => __( 'Photography contract', 'cliezoo' ),
				'category'    => 'creative',
				'tags'        => array( 'photography', 'licence' ),
				'type'        => 'licence',
				'description' => __( 'The shoot, the licence to use the pictures, and what happens if the day moves.', 'cliezoo' ),
				'work'        => __( 'We photograph the session described in the proposal and deliver the agreed number of edited pictures within ten working days.', 'cliezoo' ),
				'clauses'     => array(
					__( 'The licence', 'cliezoo' )    => __( 'You may use the pictures for your own business, in any medium, for as long as you like. The copyright stays with us, and reselling or passing them to another business needs our agreement.', 'cliezoo' ),
					__( 'People in the pictures', 'cliezoo' ) => __( 'You arrange the permission of anybody photographed at your request; we bring release forms on the day.', 'cliezoo' ),
					__( 'Moving the day', 'cliezoo' ) => __( 'A shoot moved more than a week ahead costs nothing. Inside a week, half the shoot fee is kept. Days lost to weather for outdoor work are moved free.', 'cliezoo' ),
					__( 'Paying', 'cliezoo' )         => __( 'Half on booking, half on delivery, each payable within fourteen days.', 'cliezoo' ),
				),
				'fee'         => __( 'Photography', 'cliezoo' ),
			),
			'video-contract'        => array(
				'name'        => __( 'Video production contract', 'cliezoo' ),
				'category'    => 'creative',
				'tags'        => array( 'video', 'production' ),
				'type'        => 'project',
				'description' => __( 'Script approval, the shoot, music licences and rounds of edits.', 'cliezoo' ),
				'work'        => __( 'We produce the film described in the proposal: script, shoot and edit. The script is approved in writing before the shoot; changes to it after approval are quoted.', 'cliezoo' ),
				'clauses'     => array_merge(
					array(
						__( 'Music and footage', 'cliezoo' ) => __( 'Music and stock footage are licensed in your name for the uses listed in the proposal. Using the film elsewhere may need a wider licence, which we price for you.', 'cliezoo' ),
						__( 'Edits', 'cliezoo' ) => __( 'Two rounds of edits are included. Each round is one list of changes, sent together.', 'cliezoo' ),
					),
					self::usual_clauses( $staged, $project )
				),
				'fee'         => __( 'Video production', 'cliezoo' ),
			),
			'event-contract'        => array(
				'name'        => __( 'Event services contract', 'cliezoo' ),
				'category'    => 'events',
				'tags'        => array( 'event', 'cancellation' ),
				'type'        => 'project',
				'description' => __( 'Deposits, suppliers, numbers and what cancelling costs, by date.', 'cliezoo' ),
				'work'        => __( 'We plan and run the event described in the proposal. Final guest numbers are confirmed fourteen days before; the price follows them.', 'cliezoo' ),
				'clauses'     => array(
					__( 'Suppliers', 'cliezoo' )  => __( 'We book suppliers on your behalf, with your approval, on their own terms, which we share with you before booking.', 'cliezoo' ),
					__( 'Cancelling', 'cliezoo' ) => __( "More than ninety days before: what has been spent, plus 10% of our fee.\nThirty to ninety days before: half our fee, plus what has been spent.\nUnder thirty days: our full fee, plus what has been spent.", 'cliezoo' ),
					__( 'On the day', 'cliezoo' ) => __( 'You are responsible for the behaviour of your guests and any damage they cause to the venue.', 'cliezoo' ),
					__( 'Things nobody controls', 'cliezoo' ) => __( 'If the event cannot happen because of something neither of us controls — a venue closure, severe weather, an order of the authorities — we move it to a new date at no extra fee, or refund what has not been spent.', 'cliezoo' ),
					__( 'Paying', 'cliezoo' )     => __( '40% on booking, 40% six weeks before the event, 20% after it.', 'cliezoo' ),
				),
				'fee'         => __( 'Event planning and management', 'cliezoo' ),
			),
			'software-development'  => array(
				'name'        => __( 'Software development agreement', 'cliezoo' ),
				'category'    => 'tech',
				'tags'        => array( 'software', 'development' ),
				'type'        => 'project',
				'description' => __( 'Stages, acceptance testing, the code and its licences, and the warranty period.', 'cliezoo' ),
				'work'        => __( 'We build the software described in the proposal in stages. At the end of each stage you have ten working days to test it against what was agreed; it is accepted when you say so or the ten days pass without a reported fault.', 'cliezoo' ),
				'clauses'     => array_merge(
					array(
						__( 'The code', 'cliezoo' ) => __( 'The code written for you is yours once paid for. It may use open-source components under their own licences, which we list at handover, and our own existing libraries, which you are licensed to use and change for this software.', 'cliezoo' ),
						__( 'Faults after launch', 'cliezoo' ) => __( 'For ninety days after acceptance we fix, free, anything that does not do what was agreed. New features are quoted.', 'cliezoo' ),
					),
					self::usual_clauses( $staged, $project )
				),
				'fee'         => __( 'Software development', 'cliezoo' ),
			),
			'seo-contract'          => array(
				'name'        => __( 'Search optimisation services agreement', 'cliezoo' ),
				'category'    => 'marketing',
				'tags'        => array( 'seo', 'marketing' ),
				'type'        => 'services',
				'description' => __( 'Monthly search work, with honest words about what cannot be promised.', 'cliezoo' ),
				'work'        => __( 'Each month we carry out the search optimisation work described in the proposal and report on it. Nobody controls search engines; we do not promise positions or traffic, only the work and an honest report of its results.', 'cliezoo' ),
				'clauses'     => self::usual_clauses( $monthly, __( "This runs for an initial three months, then month to month. After the first three months either of us can end it with a month's notice.", 'cliezoo' ) ),
				'fee'         => __( 'Search optimisation, monthly', 'cliezoo' ),
			),
			'social-contract'       => array(
				'name'        => __( 'Social media management agreement', 'cliezoo' ),
				'category'    => 'marketing',
				'tags'        => array( 'social', 'approval' ),
				'type'        => 'retainer',
				'description' => __( 'Posting on your behalf: approvals, account access and what happens to the accounts.', 'cliezoo' ),
				'work'        => __( 'We plan, make and publish posts on the accounts listed in the proposal, and answer comments in working hours. Nothing is published without your approval.', 'cliezoo' ),
				'clauses'     => array_merge(
					array(
						__( 'Your accounts', 'cliezoo' ) => __( 'The accounts are yours. You give us access as a user rather than your own password, and you can take it away at any time.', 'cliezoo' ),
					),
					self::usual_clauses( $monthly, $on_notice )
				),
				'fee'         => __( 'Social media management, monthly', 'cliezoo' ),
			),
			'ip-assignment'         => array(
				'name'        => __( 'Intellectual property assignment', 'cliezoo' ),
				'category'    => 'professional',
				'tags'        => array( 'ip', 'copyright' ),
				'type'        => 'licence',
				'description' => __( 'Passing the rights in finished work to the client in writing.', 'cliezoo' ),
				'work'        => __( 'This transfers to you the rights in the work listed below, made by us for you, now that it has been paid for.', 'cliezoo' ),
				'clauses'     => array(
					__( 'What passes', 'cliezoo' ) => __( 'All copyright, design rights and similar rights in the listed work, worldwide, for their full term. We will sign anything else reasonably needed to record the transfer.', 'cliezoo' ),
					__( 'What stays', 'cliezoo' )  => __( 'Our tools, methods and anything we made before or apart from this work stay ours. Where they are built into the work, you have a permanent licence to use them as part of it.', 'cliezoo' ),
					__( 'Credit', 'cliezoo' )      => __( 'We may say we made the work, and show it in our portfolio, unless you ask us in writing not to.', 'cliezoo' ),
				),
				'fee'         => '',
			),
			'design-contract'       => array(
				'name'        => __( 'Graphic design contract', 'cliezoo' ),
				'category'    => 'creative',
				'tags'        => array( 'design', 'print' ),
				'type'        => 'project',
				'description' => __( 'Concepts, rounds of changes, proofs and print sign-off.', 'cliezoo' ),
				'work'        => __( "We design the items in the proposal. Each includes the stated number of concepts and two rounds of changes.\n\nBefore anything is printed you approve a final proof; once approved, mistakes in the approved proof are not ours to pay for.", 'cliezoo' ),
				'clauses'     => self::usual_clauses( $staged, $project ),
				'fee'         => __( 'Design', 'cliezoo' ),
			),
			'hosting-agreement'     => array(
				'name'        => __( 'Hosting agreement', 'cliezoo' ),
				'category'    => 'tech',
				'tags'        => array( 'hosting', 'renewal' ),
				'type'        => 'services',
				'description' => __( 'Where your site lives, how well it stays up, and leaving whenever you like.', 'cliezoo' ),
				'work'        => __( 'We host the websites and email listed in the proposal, keep them backed up daily for thirty days, and aim for them to be up 99.9% of every month.', 'cliezoo' ),
				'clauses'     => array(
					__( 'When it is down', 'cliezoo' ) => __( 'A month below 99.9% earns a credit of a tenth of that month’s fee for each full hour over, up to the whole fee. Planned maintenance, announced two days ahead, is not counted.', 'cliezoo' ),
					__( 'Fair use', 'cliezoo' )        => __( 'You will not use the hosting for anything unlawful, for sending unsolicited email, or in a way that harms other customers on it.', 'cliezoo' ),
					__( 'Paying', 'cliezoo' )          => __( 'Yearly in advance, from the start date, payable within thirty days.', 'cliezoo' ),
					__( 'Leaving', 'cliezoo' )         => __( 'You can leave at the end of any year with thirty days’ notice, and we hand over a full copy of everything we host for you.', 'cliezoo' ),
				),
				'fee'         => __( 'Hosting, yearly', 'cliezoo' ),
			),
			'construction-contract' => array(
				'name'        => __( 'Building works contract', 'cliezoo' ),
				'category'    => 'trade',
				'tags'        => array( 'building', 'variations' ),
				'type'        => 'project',
				'description' => __( 'Stage payments, written variations, the site, insurance and the guarantee.', 'cliezoo' ),
				'work'        => __( 'We carry out the building works described in the proposal at the address it gives, starting on the agreed date. You give us access to the site, water and power during working hours.', 'cliezoo' ),
				'clauses'     => array(
					__( 'Changes', 'cliezoo' )   => __( 'Any change to the work is agreed in writing, with its price and effect on the dates, before it starts. Nothing extra is charged without that.', 'cliezoo' ),
					__( 'Paying', 'cliezoo' )    => __( 'At the stages set out in the proposal, each payable within seven days. A retention of 5% is held until thirty days after completion, for snagging.', 'cliezoo' ),
					__( 'Insurance and safety', 'cliezoo' ) => __( 'We hold public liability insurance, keep the site safe and secure, and leave it tidy at the end of each day.', 'cliezoo' ),
					__( 'Guarantee', 'cliezoo' ) => __( 'Our workmanship is guaranteed for twelve months from completion; materials carry their makers’ guarantees.', 'cliezoo' ),
					__( 'Ending it', 'cliezoo' ) => $project,
				),
				'fee'         => __( 'Building works', 'cliezoo' ),
			),
			'cleaning-contract'     => array(
				'name'        => __( 'Cleaning services agreement', 'cliezoo' ),
				'category'    => 'trade',
				'tags'        => array( 'cleaning', 'recurring' ),
				'type'        => 'services',
				'description' => __( 'The checklist, keys and alarms, missed cleans and notice.', 'cliezoo' ),
				'work'        => __( 'We clean the premises listed in the proposal on the days and to the checklist attached to it. Missed or unsatisfactory cleans reported within a working day are redone free.', 'cliezoo' ),
				'clauses'     => array(
					__( 'Keys and alarms', 'cliezoo' ) => __( 'Keys and codes are held securely, used only for cleaning, and returned when this agreement ends.', 'cliezoo' ),
					__( 'Our staff', 'cliezoo' )       => __( 'Our staff are vetted, trained and insured, and work for us, not you.', 'cliezoo' ),
					__( 'Paying', 'cliezoo' )          => $monthly,
					__( 'Ending it', 'cliezoo' )       => $on_notice,
				),
				'fee'         => __( 'Cleaning, monthly', 'cliezoo' ),
			),
			'coaching-agreement'    => array(
				'name'        => __( 'Coaching agreement', 'cliezoo' ),
				'category'    => 'professional',
				'tags'        => array( 'coaching', 'sessions' ),
				'type'        => 'services',
				'description' => __( 'What coaching is and is not, privacy, and rearranging sessions.', 'cliezoo' ),
				'work'        => __( 'We meet for the number of sessions in the proposal, working towards the goals we agree in the first. Coaching is not therapy, medical or financial advice, and we will say so if what you need is one of those.', 'cliezoo' ),
				'clauses'     => array(
					__( 'Privacy', 'cliezoo' )     => __( 'What is said in sessions stays between us, unless somebody’s safety is at risk or the law requires otherwise.', 'cliezoo' ),
					__( 'Rearranging', 'cliezoo' ) => __( 'A session moved with a day’s notice is rearranged; without it, it counts as used.', 'cliezoo' ),
					__( 'Paying', 'cliezoo' )      => __( 'Half on signing, half at the halfway session, each payable within fourteen days.', 'cliezoo' ),
				),
				'fee'         => __( 'Coaching programme', 'cliezoo' ),
			),
			'dpa'                   => array(
				'name'        => __( 'Data processing agreement', 'cliezoo' ),
				'category'    => 'professional',
				'tags'        => array( 'gdpr', 'data' ),
				'type'        => 'other',
				'description' => __( 'When we handle personal data on your behalf: what, why, and how it is kept safe.', 'cliezoo' ),
				'work'        => __( 'In doing the work, we handle personal data on your instructions. You decide why and how it is used; we use it only to do the work.', 'cliezoo' ),
				'clauses'     => array(
					__( 'What we handle', 'cliezoo' )  => __( 'The kinds of people and data, and what we do with them, are listed in the proposal. We handle nothing beyond that without your written instruction.', 'cliezoo' ),
					__( 'Keeping it safe', 'cliezoo' ) => __( 'We keep the data secure, limit access to people who need it and are bound to confidentiality, and tell you without delay — and within 48 hours — of any breach.', 'cliezoo' ),
					__( 'Others we use', 'cliezoo' )   => __( 'We use other processors only with your agreement, and on terms that protect the data as well as these.', 'cliezoo' ),
					__( 'Requests from people', 'cliezoo' ) => __( 'We help you answer requests from people about their data, and pass on any we receive.', 'cliezoo' ),
					__( 'At the end', 'cliezoo' )      => __( 'When the work ends we return or delete the data, as you choose, unless the law requires us to keep it.', 'cliezoo' ),
				),
				'fee'         => '',
			),
			'referral-agreement'    => array(
				'name'        => __( 'Referral partner agreement', 'cliezoo' ),
				'category'    => 'professional',
				'tags'        => array( 'referral', 'partner' ),
				'type'        => 'other',
				'description' => __( 'Who counts as a referral, what it earns, and when it is paid.', 'cliezoo' ),
				'work'        => __( 'You introduce businesses who may need our services. A referral counts when you introduce them to us in writing before we have been in touch with them ourselves.', 'cliezoo' ),
				'clauses'     => array(
					__( 'What it earns', 'cliezoo' )   => __( 'For each referral that becomes a paying client, you earn the percentage set out below of what they pay us in their first twelve months.', 'cliezoo' ),
					__( 'When it is paid', 'cliezoo' ) => __( 'Each quarter, for what the client has actually paid us in that quarter.', 'cliezoo' ),
					__( 'Saying so', 'cliezoo' )       => __( 'You tell the businesses you introduce that you may be paid for doing so.', 'cliezoo' ),
					__( 'Ending it', 'cliezoo' )       => __( "Either of us can end this with thirty days' notice. Referrals made before then still earn as above.", 'cliezoo' ),
				),
				'fee'         => '',
			),
		);

		$out = array();
		foreach ( $specs as $key => $spec ) {
			$out[ 'library-' . $key ] = self::contract( $spec );
		}
		return $out;
	}
}
