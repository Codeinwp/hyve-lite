import { test, expect } from '@wordpress/e2e-test-utils-playwright';

const STREAMED_REPLY =
	'<p>A &amp; B</p><img src="x" onerror="window.hyveMarkupRan = true">';

test.describe( 'Chat replies shown as text', () => {
	let postId;

	test.beforeAll( async ( { requestUtils } ) => {
		const post = await requestUtils.createPost( {
			title: 'Chat Stream Post',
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
	 * Open the post, answer the stream setup request with a token and serve
	 * the stream from a ReadableStream the test feeds through
	 * `window.hyveTestStream`.
	 *
	 * @param {import('@playwright/test').Page} page The page.
	 */
	async function openWithControlledStream( page ) {
		await page.goto( `?p=${ postId }` );
		await page.waitForFunction( () => window.hyveApp && window.hyveClient );

		await page.route(
			/.*(?:rest_route=%2Fhyve%2Fv1%2Fchat|\/wp-json\/hyve\/v1\/chat).*/,
			( route ) =>
				route.fulfill( {
					status: 200,
					contentType: 'application/json',
					body: JSON.stringify( {
						stream_token: 'e2e-token',
						thread_id: 'th-e2e',
						record_id: 1,
					} ),
				} )
		);

		await page.evaluate( () => {
			const originalFetch = window.fetch.bind( window );

			window.fetch = ( input, init ) => {
				if ( ! String( input ).includes( 'action=hyve_stream' ) ) {
					return originalFetch( input, init );
				}

				const body = new window.ReadableStream( {
					start( controller ) {
						window.hyveTestStream = controller;
					},
				} );

				return Promise.resolve(
					new window.Response( body, {
						status: 200,
						headers: { 'Content-Type': 'text/event-stream' },
					} )
				);
			};
		} );

		expect(
			await page.evaluate( () => window.hyveApp.canStream() )
		).toBeTruthy();
	}

	/**
	 * Send a message and stream the reply as two delta frames, the second one
	 * cut inside a tag, with no terminal event.
	 *
	 * @param {import('@playwright/test').Page} page The page.
	 */
	async function streamUnfinishedReply( page ) {
		await page
			.getByRole( 'textbox', { name: 'Write a reply…' } )
			.fill( 'Hello' );
		await page
			.locator( '#hyve-send-button' )
			.getByRole( 'button' )
			.click( { force: true } );

		await page.waitForFunction( () => window.hyveTestStream );
		await page.evaluate(
			( frames ) => {
				const encoder = new window.TextEncoder();

				frames.forEach( ( text ) =>
					window.hyveTestStream.enqueue(
						encoder.encode(
							`event: delta\ndata: ${ JSON.stringify( {
								text,
							} ) }\n\n`
						)
					)
				);
			},
			[ STREAMED_REPLY, '<img src="y" onerror="alert(1)"' ]
		);
	}

	/**
	 * The preview and the final bubble show the decoded text and no markup.
	 *
	 * @param {import('@playwright/test').Page} page The page.
	 * @param {Function}                        end  Ends the stream in the page.
	 */
	async function expectTextOnly( page, end ) {
		const box = page.locator( '#hyve-message-box' );

		await expect( page.locator( '#hyve-message-hyve-stream' ) ).toHaveText(
			'A & B'
		);
		await expect( box.locator( 'img[src="x"], img[src="y"]' ) ).toHaveCount(
			0
		);

		await page.evaluate( end );

		await expect( page.locator( '#hyve-message-hyve-stream' ) ).toHaveCount(
			0
		);
		await expect(
			box.locator( '.hyve-bot-message' ).filter( { hasText: 'A & B' } )
		).toHaveCount( 1 );
		await expect( box ).not.toContainText( '&amp;' );
		await expect( box.locator( 'img[src="x"], img[src="y"]' ) ).toHaveCount(
			0
		);
		expect( await page.evaluate( () => window.hyveMarkupRan ) ).toBeFalsy();
	}

	test( 'a stream that ends without its final event keeps plain text', async ( {
		page,
	} ) => {
		await openWithControlledStream( page );
		await streamUnfinishedReply( page );
		await expectTextOnly( page, () => window.hyveTestStream.close() );
	} );

	test( 'a stream that fails while reading keeps plain text', async ( {
		page,
	} ) => {
		await openWithControlledStream( page );
		await streamUnfinishedReply( page );
		await expectTextOnly( page, () =>
			window.hyveTestStream.error( new Error( 'network' ) )
		);
	} );

	/**
	 * A host that buffers the stream: no event ever reaches the widget.
	 *
	 * @param {import('@playwright/test').Page} page The page.
	 */
	async function bufferStream( page ) {
		await page.evaluate( () => {
			const originalFetch = window.fetch.bind( window );

			window.fetch = ( input, init ) =>
				String( input ).includes( 'action=hyve_stream' )
					? Promise.resolve(
							new window.Response(
								new window.ReadableStream( {
									// Aborting a real fetch fails its read.
									start( controller ) {
										init?.signal?.addEventListener(
											'abort',
											() =>
												controller.error(
													new window.DOMException(
														'Aborted',
														'AbortError'
													)
												)
										);
									},
								} ),
								{
									status: 200,
									headers: {
										'Content-Type': 'text/event-stream',
									},
								}
							)
					  )
					: originalFetch( input, init );
		} );
	}

	test( 'a stream that never answers falls back with its token and takes the served turn', async ( {
		page,
	} ) => {
		const posts = [];

		await page.goto( `?p=${ postId }` );
		await page.waitForFunction( () => window.hyveApp && window.hyveClient );

		await page.route(
			/.*(?:rest_route=%2Fhyve%2Fv1%2Fchat|\/wp-json\/hyve\/v1\/chat).*/,
			( route ) => {
				const request = route.request();
				let body;

				if ( 'POST' !== request.method() ) {
					// The stream's reply, which it recorded, served once.
					body = {
						status: 'completed',
						success: true,
						message: '<p>Served from the stream.</p>',
						thread_id: 'th-e2e',
						record_id: 77,
					};
				} else if ( 'stream' === request.postDataJSON().mode ) {
					body = {
						stream_token: 'StreamTokenE2E0000000000',
						thread_id: 'th-e2e',
						record_id: null,
					};
				} else {
					posts.push( request.postDataJSON() );
					body = {
						thread_id: 'th-e2e',
						query_run: 'StreamTokenE2E0000000000',
						record_id: null,
					};
				}

				return route.fulfill( {
					status: 200,
					contentType: 'application/json',
					body: JSON.stringify( body ),
				} );
			}
		);

		await bufferStream( page );

		await page
			.getByRole( 'textbox', { name: 'Write a reply…' } )
			.fill( 'Hello' );
		await page
			.locator( '#hyve-send-button' )
			.getByRole( 'button' )
			.click( { force: true } );

		await expect( page.getByText( 'Served from the stream.' ) ).toBeVisible(
			{ timeout: 20000 }
		);

		expect( posts ).toHaveLength( 1 );
		expect( posts[ 0 ].stream_token ).toBe( 'StreamTokenE2E0000000000' );
		expect( await page.evaluate( () => window.hyveApp.recordID ) ).toBe(
			77
		);
	} );

	test( 'a fallback whose stream failed sends the turn once more and shows the answer', async ( {
		page,
	} ) => {
		const posts = [];

		await page.goto( `?p=${ postId }` );
		await page.waitForFunction( () => window.hyveApp && window.hyveClient );

		await page.route(
			/.*(?:rest_route=%2Fhyve%2Fv1%2Fchat|\/wp-json\/hyve\/v1\/chat).*/,
			( route ) => {
				const request = route.request();
				let body;

				if ( 'POST' !== request.method() ) {
					body = request.url().includes( 'resp_retry' )
						? {
								status: 'completed',
								success: true,
								message: '<p>Answered on retry.</p>',
								thread_id: 'th-e2e',
								record_id: 88,
						  }
						: // The stream failed while the fallback waited.
						  {
								error: 'No messages found.',
								code: 'stream_failed',
						  };
				} else if ( 'stream' === request.postDataJSON().mode ) {
					body = {
						stream_token: 'StreamTokenE2E0000000000',
						thread_id: 'th-e2e',
						record_id: null,
					};
				} else {
					posts.push( request.postDataJSON() );
					body = {
						thread_id: 'th-e2e',
						query_run:
							1 === posts.length
								? 'StreamTokenE2E0000000000'
								: 'resp_retry',
						record_id: 88,
					};
				}

				return route.fulfill( {
					status: 200,
					contentType: 'application/json',
					body: JSON.stringify( body ),
				} );
			}
		);

		await bufferStream( page );

		await page
			.getByRole( 'textbox', { name: 'Write a reply…' } )
			.fill( 'Hello' );
		await page
			.locator( '#hyve-send-button' )
			.getByRole( 'button' )
			.click( { force: true } );

		await expect( page.getByText( 'Answered on retry.' ) ).toBeVisible( {
			timeout: 20000,
		} );

		expect( posts ).toHaveLength( 2 );
		expect( posts[ 1 ].stream_token ).toBe( 'StreamTokenE2E0000000000' );
	} );

	test( 'a conversation saved by an earlier version is not restored', async ( {
		page,
	} ) => {
		await page.goto( `?p=${ postId }` );
		await page.evaluate( ( message ) => {
			window.localStorage.setItem(
				'hyve-chat',
				JSON.stringify( {
					timestamp: new Date(),
					threadID: 'th-legacy',
					recordID: 1,
					messages: [
						{
							time: new Date(),
							message,
							sender: 'bot',
							id: null,
						},
					],
				} )
			);
		}, STREAMED_REPLY );

		await page.reload();
		await page.waitForFunction( () => window.hyveApp && window.hyveClient );

		const box = page.locator( '#hyve-message-box' );

		await expect( box.locator( 'img[src="x"]' ) ).toHaveCount( 0 );
		await expect( box ).not.toContainText( 'A & B' );
		expect(
			await page.evaluate( () =>
				window.localStorage.getItem( 'hyve-chat' )
			)
		).toBeNull();
		expect( await page.evaluate( () => window.hyveMarkupRan ) ).toBeFalsy();
	} );
} );
