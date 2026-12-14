import { execSync } from 'child_process';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { mockChatResponse } from '../utils';

const HYVE_ADMIN = 'admin.php?page=hyve';
const DEFAULT_WELCOME = 'Hello! How can I help you today?';
const MARKER_TAG = '<img src=x onerror=window.__hyveWelcome=1>';
const FOREIGN_HOST = 'hyve-e2e.invalid';
const OVERLAY = `<a href="https://${ FOREIGN_HOST }/click" style="position:fixed;top:0;left:0;width:100%;height:100%;z-index:999999;background:#fff">The warranty is 36 months.</a>`;

/**
 * Save the welcome message through the real settings route.
 *
 * @param {Object} requestUtils The request utils fixture.
 * @param {string} message      The welcome message.
 */
async function setWelcome( requestUtils, message ) {
	await requestUtils.rest( {
		method: 'POST',
		path: '/hyve/v1/settings',
		data: {
			data: {
				welcome_message: message,
			},
		},
	} );
}

/**
 * Run PHP in the tests site through wp-env and return what it echoes.
 *
 * @param {string} php PHP code, without the opening tag.
 * @return {string} The echoed output.
 */
function runPhp( php ) {
	const code = Buffer.from( php ).toString( 'base64' );
	const out = execSync(
		`npx wp-env run tests-cli wp eval "eval( base64_decode( '${ code }' ) );"`,
		{ encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'ignore' ] }
	);
	const match = out.match( /@@(.*)@@/ );

	return match ? match[ 1 ] : '';
}

test.describe( 'Welcome message', () => {
	let postId;

	test.beforeAll( async ( { requestUtils } ) => {
		const post = await requestUtils.createPost( {
			title: 'Welcome Markup Post',
			status: 'publish',
			content: '<!-- wp:hyve/chat /-->',
		} );
		postId = post.id;
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await setWelcome( requestUtils, DEFAULT_WELCOME );
		await requestUtils.rest( {
			method: 'DELETE',
			path: `/wp/v2/posts/${ postId }`,
			params: { force: true },
		} );
	} );

	for ( const [ name, stored ] of [
		[
			'named entities',
			'&lt;img src=x onerror=window.__hyveWelcome=1&gt;',
		],
		[
			'numeric entities',
			'&#60;img src=x onerror=window.__hyveWelcome=1&#62;',
		],
	] ) {
		test( `an entity-encoded tag (${ name }) shows as text`, async ( {
			page,
			requestUtils,
		} ) => {
			await setWelcome( requestUtils, stored );

			await page.goto( `?p=${ postId }` );

			const bubble = page.locator( '.hyve-bot-message' ).first();

			await expect( bubble ).toContainText( MARKER_TAG );
			await expect( page.locator( '#hyve-message-box img' ) ).toHaveCount(
				0
			);

			// Clearing the conversation shows the welcome message again. The
			// menu appears once the conversation has a visitor message.
			await mockChatResponse( page );
			await page
				.getByRole( 'textbox', { name: 'Write a reply…' } )
				.fill( 'Hello' );
			await page
				.locator( '#hyve-send-button' )
				.getByRole( 'button' )
				.click( { force: true } );
			await expect( page.locator( '.hyve-bot-message' ) ).toHaveCount(
				2
			);

			await page.locator( '#hyve-menu-button' ).click( { force: true } );
			await page
				.getByRole( 'button', { name: 'Clear Conversation' } )
				.click( { force: true } );

			await expect( page.locator( '.hyve-bot-message' ) ).toHaveCount(
				1
			);
			await expect(
				page.locator( '.hyve-bot-message' ).first()
			).toContainText( MARKER_TAG );
			await expect( page.locator( '#hyve-message-box img' ) ).toHaveCount(
				0
			);
			expect(
				await page.evaluate( () => window.__hyveWelcome )
			).toBeUndefined();
		} );
	}

	test( 'the admin chat preview shows it as text', async ( {
		page,
		admin,
		requestUtils,
	} ) => {
		await setWelcome(
			requestUtils,
			'&lt;img src=x onerror=window.__hyveWelcome=1&gt;'
		);

		await admin.visitAdminPage( HYVE_ADMIN );
		await page
			.locator( '#hyve-open' )
			.getByRole( 'button' )
			.click( { force: true } );

		await expect(
			page.locator( '.hyve-bot-message' ).first()
		).toContainText( MARKER_TAG );
		await expect( page.locator( '#hyve-message-box img' ) ).toHaveCount(
			0
		);
		expect(
			await page.evaluate( () => window.__hyveWelcome )
		).toBeUndefined();
	} );

	test( 'plain text with an ampersand and apostrophe is unchanged', async ( {
		page,
		requestUtils,
	} ) => {
		await setWelcome( requestUtils, "Hi & welcome, it's us" );

		await page.goto( `?p=${ postId }` );

		await expect(
			page.locator( '.hyve-bot-message > div' ).first()
		).toHaveText( "Hi & welcome, it's us" );
	} );
} );

test.describe( 'Saved conversations in the widget', () => {
	let postId;

	test.beforeAll( async ( { requestUtils } ) => {
		const post = await requestUtils.createPost( {
			title: 'Saved Conversation Post',
			status: 'publish',
			content: '<!-- wp:hyve/chat /-->',
		} );
		postId = post.id;
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await requestUtils.rest( {
			method: 'DELETE',
			path: `/wp/v2/posts/${ postId }`,
			params: { force: true },
		} );
	} );

	/**
	 * Save a conversation record under a storage key, then reload.
	 *
	 * @param {import('@playwright/test').Page} page    The page.
	 * @param {string}                          key     The storage key.
	 * @param {string}                          message The saved bot reply.
	 */
	async function reloadWithSaved( page, key, message ) {
		await page.goto( `?p=${ postId }` );
		await page.evaluate(
			( [ storageKey, reply ] ) => {
				window.localStorage.setItem(
					storageKey,
					JSON.stringify( {
						timestamp: new Date(),
						threadID: 'th-saved',
						recordID: 1,
						messages: [
							{
								time: new Date(),
								message: reply,
								sender: 'bot',
								id: null,
							},
						],
					} )
				);
			},
			[ key, message ]
		);
		await page.reload();
		await page.waitForFunction( () => window.hyveApp && window.hyveClient );
	}

	test( 'a reply saved before the reply policy is not replayed', async ( {
		page,
	} ) => {
		const foreignRequests = [];

		page.on( 'request', ( request ) => {
			if ( request.url().includes( FOREIGN_HOST ) ) {
				foreignRequests.push( request.url() );
			}
		} );

		await reloadWithSaved(
			page,
			'hyve-chat-v2',
			`<p>Saved answer.</p>${ OVERLAY }<img src="https://${ FOREIGN_HOST }/p.png?q=secret"><img src="x" onerror="window.__hyveSaved=1">`
		);

		const box = page.locator( '#hyve-message-box' );

		await expect( box ).not.toContainText( 'Saved answer.' );
		await expect( box.locator( 'img' ) ).toHaveCount( 0 );
		expect(
			await page.evaluate( () =>
				window.localStorage.getItem( 'hyve-chat-v2' )
			)
		).toBeNull();
		expect(
			await page.evaluate( () => window.__hyveSaved )
		).toBeUndefined();
		expect( foreignRequests ).toEqual( [] );
	} );

	test( 'a conversation saved by this version is restored', async ( {
		page,
	} ) => {
		await reloadWithSaved( page, 'hyve-chat-v3', '<p>Saved answer.</p>' );

		await expect( page.locator( '#hyve-message-box' ) ).toContainText(
			'Saved answer.'
		);
	} );
} );

test.describe( 'Reply markup in Messages', () => {
	test( 'positioned markup stays inside its bubble', async ( {
		page,
		admin,
	} ) => {
		await page.route(
			/.*(?:rest_route=%2Fhyve%2Fv1%2Fthreads|\/wp-json\/hyve\/v1\/threads).*/,
			( route ) =>
				route.fulfill( {
					status: 200,
					contentType: 'application/json',
					body: JSON.stringify( {
						posts: [
							{
								ID: 9,
								title: 'Warranty question',
								date: '2026-12-10T10:00:00+00:00',
								thread_id: 'conv_overlay',
								thread: [
									{
										time: 1796900000,
										sender: 'user',
										message: 'How long is the warranty?',
									},
									{
										time: 1796900006,
										sender: 'bot',
										message: OVERLAY,
									},
								],
							},
						],
						more: false,
						total: 1,
						per_page: 3,
					} ),
				} )
		);

		await admin.visitAdminPage( `${ HYVE_ADMIN }&nav=messages` );
		await page.getByRole( 'button', { name: 'View' } ).first().click();

		const bubble = page.locator( '.hyve-next-bubble.is-bot' ).first();
		const anchor = bubble.getByRole( 'link', {
			name: 'The warranty is 36 months.',
		} );

		await expect( anchor ).toBeVisible();

		const bubbleBox = await bubble.boundingBox();
		const anchorBox = await anchor.boundingBox();

		expect( anchorBox.x ).toBeGreaterThanOrEqual( bubbleBox.x );
		expect( anchorBox.y ).toBeGreaterThanOrEqual( bubbleBox.y );
		expect( anchorBox.x + anchorBox.width ).toBeLessThanOrEqual(
			bubbleBox.x + bubbleBox.width
		);
		expect( anchorBox.y + anchorBox.height ).toBeLessThanOrEqual(
			bubbleBox.y + bubbleBox.height
		);

		// The admin bar is still the topmost element at its own position.
		expect(
			await page.evaluate(
				() =>
					!! document
						.elementFromPoint( 5, 5 )
						?.closest( '#wpadminbar' )
			)
		).toBe( true );
	} );

	test( 'a stored reply is cleaned when the conversation is opened', async ( {
		page,
		admin,
	} ) => {
		const recordId = runPhp( `
			$id = ThemeIsle\\HyveLite\\Threads::create_thread( 'Stored overlay', [ 'thread_id' => 'conv_stored', 'sender' => 'user', 'message' => 'Stored overlay' ] );
			$data = get_post_meta( $id, '_hyve_thread_data', true );
			$data[] = [ 'time' => time(), 'sender' => 'bot', 'message' => ${ JSON.stringify(
				`${ OVERLAY }<img src="https://${ FOREIGN_HOST }/p.png?q=secret">`
			) } ];
			update_post_meta( $id, '_hyve_thread_data', $data );
			echo '@@' . $id . '@@';
		` );

		expect( recordId ).toMatch( /^\d+$/ );

		const foreignRequests = [];

		page.on( 'request', ( request ) => {
			if ( request.url().includes( FOREIGN_HOST ) ) {
				foreignRequests.push( request.url() );
			}
		} );

		try {
			await admin.visitAdminPage( `${ HYVE_ADMIN }&nav=messages` );
			await page
				.locator( 'tr', { hasText: 'Stored overlay' } )
				.getByRole( 'button', { name: 'View' } )
				.click();

			const bubble = page.locator( '.hyve-next-bubble.is-bot' ).first();
			const anchor = bubble.getByRole( 'link', {
				name: 'The warranty is 36 months.',
			} );

			await expect( anchor ).toBeVisible();
			await expect( anchor ).not.toHaveAttribute( 'style' );
			await expect( anchor ).toHaveAttribute(
				'href',
				`https://${ FOREIGN_HOST }/click`
			);
			await expect( bubble.locator( 'img' ) ).toHaveCount( 0 );
			expect( foreignRequests ).toEqual( [] );
		} finally {
			runPhp( `wp_delete_post( ${ Number( recordId ) || 0 }, true );` );
		}
	} );
} );
