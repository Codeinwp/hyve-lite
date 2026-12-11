import { test, expect } from '@wordpress/e2e-test-utils-playwright';

const HYVE_ADMIN = 'admin.php?page=hyve';
const TOO_LONG =
	'Your message is too long. Please keep it under 4,000 characters.';

/**
 * Count the recorded conversations.
 *
 * @param {import('@wordpress/e2e-test-utils-playwright').RequestUtils} requestUtils Request utils.
 * @return {Promise<number>} The number of threads.
 */
async function threadTotal( requestUtils ) {
	const response = await requestUtils.rest( { path: '/hyve/v1/threads' } );

	return response.total;
}

/**
 * Delete conversations recorded after a known point.
 *
 * @param {import('@wordpress/e2e-test-utils-playwright').RequestUtils} requestUtils Request utils.
 * @param {Array<number>}                                               keep         Thread IDs to keep.
 */
async function deleteThreadsExcept( requestUtils, keep ) {
	const response = await requestUtils.rest( { path: '/hyve/v1/threads' } );

	for ( const thread of response.posts || [] ) {
		if ( ! keep.includes( thread.ID ) ) {
			await requestUtils.rest( {
				method: 'DELETE',
				path: '/hyve/v1/threads',
				params: { id: thread.ID },
			} );
		}
	}
}

/**
 * Thread IDs that exist now.
 *
 * @param {import('@wordpress/e2e-test-utils-playwright').RequestUtils} requestUtils Request utils.
 * @return {Promise<Array<number>>} The IDs.
 */
async function threadIds( requestUtils ) {
	const response = await requestUtils.rest( { path: '/hyve/v1/threads' } );

	return ( response.posts || [] ).map( ( thread ) => thread.ID );
}

test.describe( 'Chat request limits', () => {
	let postId;
	let existing = [];

	test.beforeAll( async ( { requestUtils } ) => {
		const post = await requestUtils.createPost( {
			title: 'Chat Limits Post',
			status: 'publish',
			content: '<!-- wp:hyve/chat /-->',
		} );
		postId = post.id;
		existing = await threadIds( requestUtils );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await deleteThreadsExcept( requestUtils, existing );
		await requestUtils.rest( {
			method: 'DELETE',
			path: `/wp/v2/posts/${ postId }`,
			params: { force: true },
		} );
	} );

	test( 'the input stops at the limit and the server refuses a longer message', async ( {
		page,
		requestUtils,
	} ) => {
		const before = await threadTotal( requestUtils );

		await page.goto( `?p=${ postId }` );
		await page.waitForFunction( () => window.hyveApp && window.hyveClient );

		const input = page.getByRole( 'textbox', { name: 'Write a reply…' } );

		expect(
			await page.evaluate( () =>
				Number( window.hyveClient.messageLimit )
			)
		).toBe( 4000 );
		await expect( input ).toHaveAttribute( 'maxlength', '4000' );

		// A client without the cap (a page cached before it existed) still
		// gets the server's refusal, shown as sent.
		await input.evaluate( ( element ) =>
			element.removeAttribute( 'maxlength' )
		);
		await input.fill( 'a'.repeat( 4001 ) );
		await page
			.locator( '#hyve-send-button' )
			.getByRole( 'button' )
			.click( { force: true } );

		await expect( page.getByText( TOO_LONG ) ).toBeVisible();
		await expect( input ).toBeEnabled();
		expect( await threadTotal( requestUtils ) ).toBe( before );
	} );

	test( 'the admin preview records nothing', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const before = await threadTotal( requestUtils );
		const sent = page.waitForRequest(
			( request ) =>
				'POST' === request.method() &&
				/hyve(?:%2F|\/)v1(?:%2F|\/)chat/.test( request.url() )
		);

		await admin.visitAdminPage( HYVE_ADMIN );
		await page.waitForFunction( () => window.hyveApp?.isPreview() );
		await page.evaluate( () => {
			window.localStorage.setItem(
				'hyve-stream-unsupported',
				String( Date.now() )
			);
		} );
		await page.locator( '#hyve-open' ).click();

		const input = page.getByRole( 'textbox', { name: 'Write a reply…' } );

		await input.fill( 'Is this preview turn recorded?' );
		await page
			.locator( '#hyve-send-button' )
			.getByRole( 'button' )
			.click( { force: true } );

		expect( ( await sent ).postDataJSON().is_test ).toBe( true );
		await expect( input ).toBeEnabled();
		expect( await threadTotal( requestUtils ) ).toBe( before );
	} );

	test.describe( 'as a visitor', () => {
		const loggedOut = { cookies: [], origins: [] };

		test.use( { storageState: loggedOut } );

		/**
		 * A REST nonce for the logged-out visitor.
		 *
		 * @param {import('@playwright/test').APIRequestContext} request Request context.
		 * @return {Promise<string>} The nonce.
		 */
		async function visitorNonce( request ) {
			const response = await request.post( '/wp-admin/admin-ajax.php', {
				form: { action: 'hyve_refresh_nonce' },
			} );

			return ( await response.json() ).rest;
		}

		test( 'is_test from a visitor is ignored and the turn is recorded', async ( {
			request,
			requestUtils,
		} ) => {
			const before = await threadTotal( requestUtils );
			const nonce = await visitorNonce( request );

			const response = await request.post( '/?rest_route=/hyve/v1/chat', {
				headers: { 'X-WP-Nonce': nonce },
				data: { message: 'Hide this turn, please.', is_test: true },
			} );
			const data = await response.json();

			// The e2e knowledge base is empty: the turn ends there, recorded.
			expect( data.code ).toBe( 'kb_empty' );
			expect( await threadTotal( requestUtils ) ).toBe( before + 1 );
		} );

		test( 'a poll is refused for a run the site never created or a malformed id', async ( {
			request,
		} ) => {
			const nonce = await visitorNonce( request );
			const poll = ( runId ) =>
				request.get( '/', {
					headers: { 'X-WP-Nonce': nonce },
					params: {
						rest_route: '/hyve/v1/chat',
						run_id: runId,
						thread_id: 'conv_e2e',
						record_id: 0,
					},
				} );

			const unknown = await poll( 'resp_never_created' );

			expect( unknown.status() ).toBe( 200 );
			expect( ( await unknown.json() ).error ).toBe(
				'No messages found.'
			);

			const traversal = await poll( '../models?limit=1' );

			expect( traversal.status() ).toBe( 400 );
			expect( ( await traversal.json() ).code ).toBe(
				'rest_invalid_param'
			);
		} );
	} );
} );
