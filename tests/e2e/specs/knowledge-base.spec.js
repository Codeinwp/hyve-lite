import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { HYVE_DATA_API_ROUTE_PATTERN, isDataCountsRequest } from '../utils';

const HYVE_ADMIN = 'admin.php?page=hyve';

/**
 * Posts returned by the mocked WordPress drill listing, one per visibility
 * type. Order matters: the per-row "Add" buttons are matched by index below.
 */
const MOCK_POSTS = [
	{ ID: 201, title: 'Pickleball Rules', type: 'post', visibility: 'public' },
	{
		ID: 202,
		title: 'Internal Refund Policy',
		type: 'post',
		visibility: 'private',
	},
	{
		ID: 203,
		title: 'Partner Discount Codes',
		type: 'post',
		visibility: 'password',
	},
];

/**
 * Build indexed-content rows for the unified listing mock.
 *
 * @param {number} count  How many rows to build.
 * @param {number} offset Starting index for IDs and titles.
 * @return {Object[]} Rows shaped like the `/data?status=included` response.
 */
const indexedRows = ( count, offset = 0 ) =>
	Array.from( { length: count }, ( _, index ) => ( {
		ID: 1000 + offset + index,
		title: `Indexed Post ${ offset + index + 1 }`,
		type: 'post',
		chunks: 1,
	} ) );

/**
 * Mock every `/data` request the Knowledge Base screen makes.
 *
 * @param {import("@playwright/test").Page} page     The page.
 * @param {Object}                          handlers Response overrides keyed by request kind.
 */
async function mockDataApi( page, handlers = {} ) {
	await page.route( HYVE_DATA_API_ROUTE_PATTERN, async ( route ) => {
		const request = route.request();
		const url = request.url();

		if ( isDataCountsRequest( url ) ) {
			await route.fulfill( {
				status: 200,
				contentType: 'application/json',
				body: JSON.stringify(
					handlers.counts ?? { pending: 0, moderation: 0 }
				),
			} );
			return;
		}

		// apiFetch tunnels DELETE as POST with a method-override header.
		const method =
			request.headers()[ 'x-http-method-override' ] ?? request.method();

		if ( 'DELETE' === method ) {
			if ( handlers.onDelete ) {
				handlers.onDelete( url );
			}

			await route.fulfill( {
				status: 200,
				contentType: 'application/json',
				body: JSON.stringify( true ),
			} );
			return;
		}

		if ( 'POST' === method ) {
			if ( handlers.onAdd ) {
				handlers.onAdd( request.postDataJSON() );
			}

			await route.fulfill( {
				status: 200,
				contentType: 'application/json',
				body: JSON.stringify(
					'function' === typeof handlers.addResponse
						? handlers.addResponse()
						: handlers.addResponse ?? true
				),
			} );
			return;
		}

		if ( url.includes( 'status=included' ) && handlers.included ) {
			await route.fulfill( {
				status: 200,
				contentType: 'application/json',
				body: JSON.stringify( handlers.included( url ) ),
			} );
			return;
		}

		if ( url.includes( 'status=pending' ) && handlers.pending ) {
			await route.fulfill( {
				status: 200,
				contentType: 'application/json',
				body: JSON.stringify( handlers.pending ),
			} );
			return;
		}

		if ( url.includes( 'status=moderation' ) && handlers.moderation ) {
			await route.fulfill( {
				status: 200,
				contentType: 'application/json',
				body: JSON.stringify( handlers.moderation ),
			} );
			return;
		}

		// The WordPress drill listing carries no status filter.
		if ( ! url.includes( 'status=' ) && handlers.listing ) {
			await route.fulfill( {
				status: 200,
				contentType: 'application/json',
				body: JSON.stringify( handlers.listing ),
			} );
			return;
		}

		await route.continue();
	} );
}

const openWordPressDrill = async ( page, admin ) => {
	await admin.visitAdminPage( `${ HYVE_ADMIN }&nav=kb&sub=source-wordpress` );

	// Wait for the (debounced) listing to render.
	await expect( page.getByText( 'Pickleball Rules' ) ).toBeVisible();
};

test.describe( 'Knowledge Base', () => {
	test( 'all sources grid shows WordPress and pro-locked cards', async ( {
		page,
		admin,
	} ) => {
		await admin.visitAdminPage( `${ HYVE_ADMIN }&nav=kb` );

		const grid = page.locator( '.hyve-next-src' );

		await expect(
			grid.getByRole( 'button', { name: /WordPress/ } )
		).toBeVisible();
		await expect(
			grid.getByRole( 'button', { name: /Custom Data/ } )
		).toBeVisible();
		await expect(
			grid.getByRole( 'button', { name: /Website URL/ } )
		).toBeVisible();
		await expect(
			grid.getByRole( 'button', { name: /Sitemap/ } )
		).toBeVisible();
		await expect(
			grid.getByRole( 'button', { name: /Documents/ } )
		).toBeVisible();

		// Every pro source is badged on the free plan.
		await expect( grid.getByText( 'Pro', { exact: true } ) ).toHaveCount(
			4
		);

		// FAQ is a Pro-badged subnav entry.
		await expect(
			page.getByRole( 'button', { name: 'FAQ' } )
		).toBeVisible();
	} );

	test( 'locked sources show a dummy preview and an upsell', async ( {
		page,
		admin,
	} ) => {
		await admin.visitAdminPage( `${ HYVE_ADMIN }&nav=kb` );

		await page.getByRole( 'button', { name: /Custom Data/ } ).click();

		await expect(
			page.getByText( 'Custom Data is a Premium feature' )
		).toBeVisible();
		await expect(
			page.getByText( 'Halloween Limited Time Deal Information' )
		).toBeVisible();
		await expect(
			page
				.locator( '.hyve-next-act__upsell' )
				.getByRole( 'link', { name: 'Upgrade to Pro' } )
		).toBeVisible();

		// The back link returns to the sources grid.
		await page.getByRole( 'button', { name: '← All sources' } ).click();
		await expect(
			page.getByRole( 'heading', { name: 'Add a source' } )
		).toBeVisible();

		// Spot-check a second source for its own copy.
		await page.getByRole( 'button', { name: /Sitemap/ } ).click();
		await expect(
			page.getByText( 'Sitemap Crawling is a Premium feature' )
		).toBeVisible();
	} );

	test( 'locked FAQ shows the preview questions and upsell', async ( {
		page,
		admin,
	} ) => {
		await admin.visitAdminPage( `${ HYVE_ADMIN }&nav=kb&sub=faq` );

		await expect(
			page.getByText( 'FAQ is a Premium feature' )
		).toBeVisible();
		await expect(
			page.getByText( 'How do I reset my password?' )
		).toBeVisible();
		await expect(
			page
				.locator( '.hyve-next-act__upsell' )
				.getByRole( 'link', { name: 'Upgrade to Pro' } )
		).toBeVisible();
	} );

	test( 'indexed content lists rows with count, chunks chip and pagination', async ( {
		page,
		admin,
	} ) => {
		await mockDataApi( page, {
			included: ( url ) =>
				url.includes( 'offset=20' )
					? {
							posts: indexedRows( 5, 20 ),
							more: false,
							total: 25,
							per_page: 20,
							totalChunks: '123',
					  }
					: {
							posts: indexedRows( 20 ),
							more: true,
							total: 25,
							per_page: 20,
							totalChunks: '123',
					  },
		} );

		await admin.visitAdminPage( `${ HYVE_ADMIN }&nav=kb` );

		await expect(
			page.getByText( 'Indexed Post 1', { exact: true } )
		).toBeVisible();
		await expect( page.getByText( '25 results' ) ).toBeVisible();
		await expect( page.getByText( '123 chunks' ) ).toBeVisible();
		await expect( page.getByText( 'Page 1 of 2' ) ).toBeVisible();

		await page.getByRole( 'button', { name: 'Next' } ).click();

		await expect( page.getByText( 'Indexed Post 21' ) ).toBeVisible();
		await expect( page.getByText( 'Page 2 of 2' ) ).toBeVisible();

		await page.getByRole( 'button', { name: 'Previous' } ).click();
		await expect( page.getByText( 'Page 1 of 2' ) ).toBeVisible();
	} );

	test( 'an unknown chunk count is labelled unavailable, not zero', async ( {
		page,
		admin,
	} ) => {
		// Connect mode with no answer from the platform: the listing reports
		// the count as null.
		await mockDataApi( page, {
			included: () => ( {
				posts: indexedRows( 2 ),
				more: false,
				total: 2,
				per_page: 20,
				totalChunks: null,
			} ),
		} );

		await admin.visitAdminPage( `${ HYVE_ADMIN }&nav=kb` );

		await expect(
			page.getByText( 'Indexed Post 1', { exact: true } )
		).toBeVisible();
		await expect(
			page.getByText( 'Chunk count unavailable' )
		).toBeVisible();
		await expect( page.getByText( '0 chunks' ) ).toBeHidden();
	} );

	test( 'indexing failures surface a warn chip and the stored error', async ( {
		page,
		admin,
	} ) => {
		await mockDataApi( page, {
			included: () => ( {
				posts: [
					{
						ID: 1001,
						title: 'Broken Post',
						type: 'post',
						chunks: 0,
						error: 'The provider rejected the request.',
					},
				],
				more: false,
				total: 1,
				per_page: 20,
				totalChunks: '3',
			} ),
		} );

		await admin.visitAdminPage( `${ HYVE_ADMIN }&nav=kb` );

		await expect(
			page.getByText( 'Indexing failed', { exact: true } )
		).toBeVisible();
		await expect(
			page.getByText(
				'Indexing failed: The provider rejected the request.'
			)
		).toBeVisible();
	} );

	test( 'Connect mode labels unsynced rows with the sync state and its reason', async ( {
		page,
		admin,
	} ) => {
		await mockDataApi( page, {
			included: () => ( {
				posts: [
					{
						ID: 1001,
						title: 'Unsynced Post',
						type: 'post',
						chunks: 0,
						synced: false,
					},
				],
				more: false,
				total: 1,
				per_page: 20,
				totalChunks: '0',
			} ),
		} );

		await admin.visitAdminPage( `${ HYVE_ADMIN }&nav=kb` );
		await expect(
			page.getByText( 'Unsynced Post', { exact: true } )
		).toBeVisible();

		// Drive the store the way the sync status endpoint does, so the
		// screen reacts without the hosted platform.
		const reason =
			'Hyve Connect could not be reached. Syncing resumes once it is available again.';
		await page.evaluate( ( message ) => {
			window.wp.data.dispatch( 'hyve' ).setAiMode( 'hyve_connect' );
			window.wp.data.dispatch( 'hyve' ).setConnectSync( {
				blocked: true,
				quota: { kind: 'unavailable' },
				message,
			} );
		}, reason );

		await expect(
			page.getByText( 'Sync paused', { exact: true } )
		).toBeVisible();
		await expect( page.getByText( reason ) ).toBeVisible();

		await page.evaluate( () =>
			window.wp.data.dispatch( 'hyve' ).setConnectSync( {
				blocked: true,
				quota: { kind: 'storage', limit: 100, used: 100 },
				message: 'Over the free limit',
			} )
		);

		await expect(
			page.getByText( 'Over plan limit', { exact: true } )
		).toBeVisible();
		await expect( page.getByText( reason ) ).toBeHidden();

		await page.evaluate( () =>
			window.wp.data.dispatch( 'hyve' ).setConnectSync( {
				blocked: false,
				in_progress: true,
			} )
		);

		await expect(
			page.getByText( 'Waiting to sync', { exact: true } )
		).toBeVisible();
	} );

	test( 'a background import shows its progress and refreshes until done', async ( {
		page,
		admin,
	} ) => {
		let polls = 0;

		await mockDataApi( page, {
			included: () => {
				polls++;

				return {
					posts: [
						{
							ID: 1001,
							title: 'Large Import',
							type: 'post',
							chunks: polls > 1 ? 13 : 0,
							...( polls > 1
								? {}
								: {
										ingestion: {
											status: 'queued',
											phase: 'moderation',
											completed: 2,
											total: 13,
											retry_at: 0,
										},
								  } ),
						},
					],
					more: false,
					total: 1,
					per_page: 20,
					totalChunks: polls > 1 ? '13' : '0',
				};
			},
		} );

		await admin.visitAdminPage( `${ HYVE_ADMIN }&nav=kb` );

		const progress = page.getByText( 'Checking 2 of 13', { exact: true } );

		await expect( progress ).toBeVisible();

		// The next poll, five seconds later, reports the import as done.
		await expect( progress ).toBeHidden( { timeout: 10000 } );
		await expect( page.getByText( '13 chunks' ) ).toBeVisible();

		// No active import is left, so polling stops.
		const settledPolls = polls;
		await page.waitForTimeout( 6000 );
		expect( polls ).toBe( settledPolls );
	} );

	test( 'a background import names why it is waiting', async ( {
		page,
		admin,
	} ) => {
		const later = Math.floor( Date.now() / 1000 ) + 600;

		await mockDataApi( page, {
			included: () => ( {
				posts: [
					{
						ID: 1001,
						title: 'Rate Limited Import',
						type: 'post',
						chunks: 0,
						ingestion: {
							status: 'queued',
							phase: 'moderation',
							completed: 30,
							total: 34,
							retry_at: later,
							wait: 'rate_limit',
						},
					},
					{
						ID: 1002,
						title: 'Failing Import',
						type: 'post',
						chunks: 0,
						ingestion: {
							status: 'queued',
							phase: 'embedding',
							completed: 10,
							total: 34,
							retry_at: later,
							wait: 'retry',
						},
					},
				],
				more: false,
				total: 2,
				per_page: 20,
				totalChunks: '0',
			} ),
		} );

		await admin.visitAdminPage( `${ HYVE_ADMIN }&nav=kb` );

		await expect(
			page.getByText( 'Checking 30 of 34, waiting for the API limit', {
				exact: true,
			} )
		).toBeVisible();
		await expect(
			page.getByText( 'Embedding 10 of 34, retrying after an error', {
				exact: true,
			} )
		).toBeVisible();
	} );

	test( 'an add handed to the background queue says so', async ( {
		page,
		admin,
	} ) => {
		await mockDataApi( page, {
			listing: {
				posts: MOCK_POSTS,
				more: false,
				total: 3,
				per_page: 20,
				totalChunks: '0',
			},
			addResponse: {
				success: true,
				queued: true,
				ingestion: {
					status: 'queued',
					phase: 'moderation',
					completed: 0,
					total: 13,
					retry_at: 0,
				},
			},
		} );
		await openWordPressDrill( page, admin );

		await page
			.getByRole( 'button', { name: 'Add', exact: true } )
			.nth( 0 )
			.click();

		await expect(
			page
				.getByTestId( 'snackbar' )
				.getByText( 'Content is queued for indexing.' )
		).toBeVisible();
	} );

	test( 'removing indexed content asks for confirmation first', async ( {
		page,
		admin,
	} ) => {
		const deleted = [];

		await mockDataApi( page, {
			included: () => ( {
				posts: [
					{
						ID: 1001,
						title: 'Old Landing Page',
						type: 'post',
						chunks: 2,
					},
				],
				more: false,
				total: 1,
				per_page: 20,
				totalChunks: '2',
			} ),
			onDelete: ( url ) => deleted.push( url ),
		} );

		await admin.visitAdminPage( `${ HYVE_ADMIN }&nav=kb` );

		await page.getByRole( 'button', { name: 'Remove' } ).click();

		await expect(
			page.getByRole( 'heading', {
				name: 'Remove from the Knowledge Base?',
			} )
		).toBeVisible();
		await expect(
			page.getByText( 'The content itself stays on your site' )
		).toBeVisible();

		// Cancel aborts without a request.
		await page.getByRole( 'button', { name: 'Cancel' } ).click();
		expect( deleted ).toHaveLength( 0 );

		// Confirming fires the DELETE.
		await page.getByRole( 'button', { name: 'Remove' } ).first().click();
		await page
			.locator( '.hyve-next-modal' )
			.getByRole( 'button', { name: 'Remove' } )
			.click();

		await expect( page.getByTestId( 'snackbar' ) ).toBeVisible();
		expect( deleted ).toHaveLength( 1 );
		expect( deleted[ 0 ] ).toContain( 'id=1001' );
	} );

	test( 'a refused post keeps its reason in the picker', async ( {
		page,
		admin,
	} ) => {
		await mockDataApi( page, {
			listing: {
				posts: [
					...MOCK_POSTS,
					{
						ID: 204,
						title: 'Checkout',
						type: 'page',
						visibility: 'public',
						error: 'There is no text content to index.',
					},
				],
				more: false,
				total: 4,
				per_page: 20,
				totalChunks: '0',
			},
		} );
		await openWordPressDrill( page, admin );

		await expect(
			page.getByText(
				'Indexing failed: There is no text content to index.'
			)
		).toBeVisible();
	} );

	test( 'a failed add shows its reason on the row', async ( {
		page,
		admin,
	} ) => {
		await mockDataApi( page, {
			listing: {
				posts: MOCK_POSTS,
				more: false,
				total: 3,
				per_page: 20,
				totalChunks: '0',
			},
			addResponse: {
				error: 'There is no text content to index.',
				code: 'empty_content',
			},
		} );
		await openWordPressDrill( page, admin );

		await page
			.getByRole( 'button', { name: 'Add', exact: true } )
			.nth( 0 )
			.click();

		await expect(
			page.getByText(
				'Indexing failed: There is no text content to index.'
			)
		).toBeVisible();
	} );

	test( 'a successful add clears the reason left by an earlier attempt', async ( {
		page,
		admin,
	} ) => {
		let attempts = 0;

		await mockDataApi( page, {
			listing: {
				posts: MOCK_POSTS,
				more: false,
				total: 3,
				per_page: 20,
				totalChunks: '0',
			},
			addResponse: () =>
				1 === ++attempts
					? {
							error: 'There is no text content to index.',
							code: 'empty_content',
					  }
					: true,
		} );
		await openWordPressDrill( page, admin );

		const reason = page.getByText(
			'Indexing failed: There is no text content to index.'
		);

		await page
			.getByRole( 'button', { name: 'Add', exact: true } )
			.nth( 0 )
			.click();
		await expect( reason ).toBeVisible();

		await page
			.getByRole( 'button', { name: 'Add', exact: true } )
			.nth( 0 )
			.click();

		await expect(
			page.getByText( 'Added', { exact: true } )
		).toBeVisible();
		await expect( reason ).toBeHidden();
	} );

	test( 'a moderation rejection clears the stored reason on the row', async ( {
		page,
		admin,
	} ) => {
		await mockDataApi( page, {
			listing: {
				posts: [
					{
						...MOCK_POSTS[ 0 ],
						error: 'There is no text content to index.',
					},
				],
				more: false,
				total: 1,
				per_page: 20,
				totalChunks: '0',
			},
			addResponse: {
				error: 'The content failed moderation policies.',
				code: 'content_failed_moderation',
				review: { harassment: 0.9 },
			},
		} );
		await openWordPressDrill( page, admin );

		const reason = page.getByText(
			'Indexing failed: There is no text content to index.'
		);

		await expect( reason ).toBeVisible();

		await page
			.getByRole( 'button', { name: 'Add', exact: true } )
			.nth( 0 )
			.click();

		await expect( reason ).toBeHidden();
	} );

	test( 'a success with a warning shows the warning on the row', async ( {
		page,
		admin,
	} ) => {
		await mockDataApi( page, {
			listing: {
				posts: MOCK_POSTS,
				more: false,
				total: 3,
				per_page: 20,
				totalChunks: '0',
			},
			addResponse: { success: true, warning: 'Rate limit reached.' },
		} );
		await openWordPressDrill( page, admin );

		await page
			.getByRole( 'button', { name: 'Add', exact: true } )
			.nth( 0 )
			.click();

		await expect(
			page.getByText( 'Added', { exact: true } )
		).toBeVisible();
		await expect(
			page.getByText( 'Indexing failed: Rate limit reached.' )
		).toBeVisible();
	} );

	test( 'a request that fails before the server keeps the stored reason', async ( {
		page,
		admin,
	} ) => {
		await mockDataApi( page, {
			listing: {
				posts: [
					{
						...MOCK_POSTS[ 0 ],
						error: 'There is no text content to index.',
					},
				],
				more: false,
				total: 1,
				per_page: 20,
				totalChunks: '0',
			},
		} );

		// Registered last, so it answers the add before the mock above does.
		await page.route( HYVE_DATA_API_ROUTE_PATTERN, ( route ) =>
			'POST' === route.request().method()
				? route.fulfill( {
						status: 500,
						contentType: 'application/json',
						body: JSON.stringify( {
							code: 'internal_server_error',
							message: 'The server could not be reached.',
						} ),
				  } )
				: route.fallback()
		);
		await openWordPressDrill( page, admin );

		const reason = page.getByText(
			'Indexing failed: There is no text content to index.'
		);

		await expect( reason ).toBeVisible();

		await page
			.getByRole( 'button', { name: 'Add', exact: true } )
			.nth( 0 )
			.click();

		await expect(
			page.getByRole( 'button', { name: 'Add', exact: true } ).nth( 0 )
		).toBeEnabled();
		await expect( reason ).toBeVisible();
	} );

	test( 'overriding moderation shows the warning the override returned', async ( {
		page,
		admin,
	} ) => {
		let attempts = 0;

		await mockDataApi( page, {
			listing: {
				posts: MOCK_POSTS,
				more: false,
				total: 3,
				per_page: 20,
				totalChunks: '0',
			},
			addResponse: () =>
				1 === ++attempts
					? {
							error: 'The content failed moderation policies.',
							code: 'content_failed_moderation',
							review: { harassment: 0.9 },
					  }
					: { success: true, warning: 'Rate limit reached.' },
		} );
		await openWordPressDrill( page, admin );

		await page
			.getByRole( 'button', { name: 'Add', exact: true } )
			.nth( 0 )
			.click();
		await page
			.getByRole( 'button', { name: 'Override moderation' } )
			.click();

		await expect(
			page.getByText( 'Added', { exact: true } )
		).toBeVisible();
		await expect(
			page.getByText( 'Indexing failed: Rate limit reached.' )
		).toBeVisible();
	} );

	test( 'public post is added without confirmation', async ( {
		page,
		admin,
	} ) => {
		const added = [];
		await mockDataApi( page, {
			listing: {
				posts: MOCK_POSTS,
				more: false,
				total: 3,
				per_page: 20,
				totalChunks: '0',
			},
			onAdd: ( body ) => added.push( body?.data?.ID ),
		} );
		await openWordPressDrill( page, admin );

		await page
			.getByRole( 'button', { name: 'Add', exact: true } )
			.nth( 0 )
			.click();

		await expect(
			page.getByRole( 'heading', { name: 'Add restricted content?' } )
		).toBeHidden();
		await expect(
			page.getByText( 'Added', { exact: true } )
		).toBeVisible();
		expect( added ).toEqual( [ 201 ] );
	} );

	test( 'private post asks for confirmation and Cancel aborts', async ( {
		page,
		admin,
	} ) => {
		const added = [];
		await mockDataApi( page, {
			listing: {
				posts: MOCK_POSTS,
				more: false,
				total: 3,
				per_page: 20,
				totalChunks: '0',
			},
			onAdd: ( body ) => added.push( body?.data?.ID ),
		} );
		await openWordPressDrill( page, admin );

		await page
			.getByRole( 'button', { name: 'Add', exact: true } )
			.nth( 1 )
			.click();

		await expect(
			page.getByRole( 'heading', { name: 'Add restricted content?' } )
		).toBeVisible();
		await expect(
			page.getByText( 'This is a private post.' )
		).toBeVisible();

		await page.getByRole( 'button', { name: 'Cancel' } ).click();

		await expect(
			page.getByRole( 'heading', { name: 'Add restricted content?' } )
		).toBeHidden();
		expect( added ).toEqual( [] );
	} );

	test( 'private post is added after confirming', async ( {
		page,
		admin,
	} ) => {
		const added = [];
		await mockDataApi( page, {
			listing: {
				posts: MOCK_POSTS,
				more: false,
				total: 3,
				per_page: 20,
				totalChunks: '0',
			},
			onAdd: ( body ) => added.push( body?.data?.ID ),
		} );
		await openWordPressDrill( page, admin );

		await page
			.getByRole( 'button', { name: 'Add', exact: true } )
			.nth( 1 )
			.click();
		await page.getByRole( 'button', { name: 'Add anyway' } ).click();

		await expect(
			page.getByText( 'Added', { exact: true } )
		).toBeVisible();
		expect( added ).toEqual( [ 202 ] );
	} );

	test( 'password-protected post shows a password-specific warning', async ( {
		page,
		admin,
	} ) => {
		await mockDataApi( page, {
			listing: {
				posts: MOCK_POSTS,
				more: false,
				total: 3,
				per_page: 20,
				totalChunks: '0',
			},
		} );
		await openWordPressDrill( page, admin );

		await page
			.getByRole( 'button', { name: 'Add', exact: true } )
			.nth( 2 )
			.click();

		await expect(
			page.getByRole( 'heading', { name: 'Add restricted content?' } )
		).toBeVisible();
		await expect(
			page.getByText( 'This is a password-protected post.' )
		).toBeVisible();
	} );

	test( 'bulk add with restricted items offers to skip them', async ( {
		page,
		admin,
	} ) => {
		const added = [];
		await mockDataApi( page, {
			listing: {
				posts: MOCK_POSTS,
				more: false,
				total: 3,
				per_page: 20,
				totalChunks: '0',
			},
			onAdd: ( body ) => added.push( body?.data?.ID ),
		} );
		await openWordPressDrill( page, admin );

		await page.getByLabel( 'Select all on this page' ).check();

		await expect( page.getByText( '3 items selected' ) ).toBeVisible();

		await page
			.getByRole( 'button', { name: 'Add 3 to the Knowledge Base' } )
			.click();

		await expect(
			page.getByRole( 'heading', { name: 'Add restricted content?' } )
		).toBeVisible();
		await expect(
			page.getByText(
				'2 selected items are private or password protected'
			)
		).toBeVisible();

		await page.getByRole( 'button', { name: 'Skip them' } ).click();

		await expect( page.getByTestId( 'snackbar' ) ).toBeVisible();
		expect( added ).toEqual( [ 201 ] );
	} );

	test( 'chunk limit disables adding and shows the notice', async ( {
		page,
		admin,
	} ) => {
		await mockDataApi( page, {
			listing: {
				posts: MOCK_POSTS,
				more: false,
				total: 3,
				per_page: 20,
				totalChunks: '500',
			},
		} );
		await openWordPressDrill( page, admin );

		await expect(
			page.getByText( 'You have reached the limit of posts' )
		).toBeVisible();
		await expect(
			page.getByRole( 'button', { name: 'Add', exact: true } ).nth( 0 )
		).toBeDisabled();
	} );

	test( 'needs attention lists both queues and Review opens the moderation modal', async ( {
		page,
		admin,
	} ) => {
		await mockDataApi( page, {
			counts: { pending: 1, moderation: 1 },
			pending: {
				posts: [ { ID: 301, title: 'Edited Post', type: 'post' } ],
				more: false,
				totalChunks: '5',
			},
			moderation: {
				posts: [
					{
						ID: 302,
						title: 'Flagged Post',
						type: 'post',
						content: 'Flagged content',
						review: { hate: 0.5 },
					},
				],
				more: false,
				totalChunks: '5',
			},
		} );

		await admin.visitAdminPage( `${ HYVE_ADMIN }&nav=kb&sub=attention` );

		await expect( page.getByText( 'Edited Post' ) ).toBeVisible();
		await expect( page.getByText( 'Flagged Post' ) ).toBeVisible();
		await expect( page.getByText( 'Edited since indexing' ) ).toBeVisible();
		await expect(
			page.getByText( 'Failed moderation', { exact: true } )
		).toBeVisible();
		await expect(
			page.getByRole( 'button', { name: 'Update all' } )
		).toBeVisible();

		// The badge on the subnav reflects the merged count.
		await expect( page.locator( '.hyve-next__subbadge' ) ).toHaveText(
			'2'
		);

		await page.getByRole( 'button', { name: 'Review' } ).click();

		await expect(
			page.getByRole( 'heading', {
				name: 'Failed Moderation: Flagged Post',
			} )
		).toBeVisible();
		await expect(
			page.getByRole( 'button', { name: 'Override moderation' } )
		).toBeVisible();
	} );

	test( 'the posts screen offers Add to Hyve only for published or private posts', async ( {
		page,
		admin,
		requestUtils,
	} ) => {
		const published = await requestUtils.createPost( {
			title: 'Hyve row action published',
			status: 'publish',
		} );
		const draft = await requestUtils.createPost( {
			title: 'Hyve row action draft',
			status: 'draft',
		} );

		try {
			await admin.visitAdminPage( 'edit.php' );

			await expect(
				page.locator(
					`#post-${ published.id } .hyve-row-action-btn[data-action="add"]`
				)
			).toHaveCount( 1 );
			await expect(
				page.locator( `#post-${ draft.id } .hyve-row-action-btn` )
			).toHaveCount( 0 );
		} finally {
			for ( const post of [ published, draft ] ) {
				await requestUtils.rest( {
					method: 'DELETE',
					path: `/wp/v2/posts/${ post.id }`,
					params: { force: true },
				} );
			}
		}
	} );
} );
