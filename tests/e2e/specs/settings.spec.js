import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { HYVE_SETTINGS_API_ROUTE_PATTERN } from '../utils';

const HYVE_ADMIN = 'admin.php?page=hyve';

/**
 * Capture settings saves; GET requests pass through to the real endpoint.
 *
 * @param {import("@playwright/test").Page} page  The page.
 * @param {Object[]}                        saves Captured POST payloads.
 */
async function captureSettingsSaves( page, saves ) {
	await page.route( HYVE_SETTINGS_API_ROUTE_PATTERN, async ( route ) => {
		const request = route.request();

		if ( 'POST' === request.method() ) {
			saves.push( request.postDataJSON() );
			await route.fulfill( {
				status: 200,
				contentType: 'application/json',
				body: JSON.stringify( {
					success: 'Settings saved.',
				} ),
			} );
			return;
		}

		await route.continue();
	} );
}

test.describe( 'Settings', () => {
	test( 'side nav renders grouped panels with the default active', async ( {
		page,
		admin,
	} ) => {
		await admin.visitAdminPage( `${ HYVE_ADMIN }&nav=settings` );

		const nav = page.getByRole( 'navigation', {
			name: 'Settings sections',
		} );

		// Group headings.
		await expect( nav.getByText( 'Chat', { exact: true } ) ).toBeVisible();
		await expect( nav.getByText( 'AI', { exact: true } ) ).toBeVisible();
		await expect( nav.getByText( 'Integrations' ) ).toBeVisible();
		await expect( nav.getByText( 'Plugin' ) ).toBeVisible();

		// Behavior is the default panel.
		await expect(
			nav.getByRole( 'button', { name: 'Behavior' } )
		).toHaveAttribute( 'aria-current', 'page' );
		await expect(
			page.getByText( 'Where should Hyve appear?' ).first()
		).toBeVisible();
	} );

	test( 'visibility: select a mode, add a URL rule and save', async ( {
		page,
		admin,
	} ) => {
		const saves = [];
		await captureSettingsSaves( page, saves );

		await admin.visitAdminPage( `${ HYVE_ADMIN }&nav=settings` );

		await expect(
			page.getByRole( 'radio', { name: 'Show on all pages' } )
		).toBeVisible();

		// The URL box only shows for include/exclude modes.
		await expect( page.getByText( 'Content URLs' ) ).toBeHidden();

		await page
			.getByRole( 'radio', { name: 'Only on selected content' } )
			.check();

		await expect( page.getByText( 'Content URLs' ) ).toBeVisible();

		await page.getByRole( 'button', { name: 'Add URL rule' } ).click();
		await page.getByPlaceholder( '/example-page/' ).fill( '/shop/' );

		await page
			.getByRole( 'button', { name: 'Save changes' } )
			.first()
			.click();

		await expect( page.getByTestId( 'snackbar' ) ).toBeVisible();

		expect( saves[ 0 ]?.data?.display_mode ).toBe( 'include' );
		expect( saves[ 0 ]?.data?.display_rules?.[ 0 ]?.path ).toBe( '/shop/' );
	} );

	test( 'visibility: manual mode hides the URL box', async ( {
		page,
		admin,
	} ) => {
		await admin.visitAdminPage( `${ HYVE_ADMIN }&nav=settings` );

		await page
			.getByRole( 'radio', { name: "Don't show automatically" } )
			.check();

		await expect( page.getByText( 'Content URLs' ) ).toBeHidden();
	} );

	test( 'behavior: suggestions are locked on the free plan', async ( {
		page,
		admin,
	} ) => {
		await admin.visitAdminPage( `${ HYVE_ADMIN }&nav=settings` );

		await expect(
			page.getByText( 'Greet visitors with ready-made questions' )
		).toBeVisible();
		await expect(
			page.getByLabel( 'Suggested question 1' )
		).toBeDisabled();
	} );

	test( 'behavior: proactive message is locked on the free plan', async ( {
		page,
		admin,
	} ) => {
		await admin.visitAdminPage( `${ HYVE_ADMIN }&nav=settings` );

		const card = page.locator( '.hyve-next-card', {
			hasText: 'Proactive message',
		} );

		await expect(
			card.getByText( 'Start conversations before visitors do' )
		).toBeVisible();
		await expect(
			card.getByRole( 'link', { name: 'Upgrade to Pro' } )
		).toBeVisible();

		// The trigger select is locked on Disabled, so the invite message
		// field stays hidden and no teaser can ever be configured.
		await expect( card.getByLabel( 'Trigger' ) ).toBeDisabled();
		await expect( card.getByLabel( 'Trigger' ) ).toHaveValue( 'none' );
		await expect( card.getByLabel( 'Invite message' ) ).toBeHidden();
	} );

	test( 'behavior: privacy notice warns when no policy page is set', async ( {
		page,
		admin,
	} ) => {
		await admin.visitAdminPage( `${ HYVE_ADMIN }&nav=settings` );

		const row = page
			.locator( '.hyve-next-field' )
			.filter( { hasText: 'Privacy notice' } );

		// Enabling the toggle surfaces the missing-page warning (the test
		// site has no Privacy Policy page configured).
		await row.getByRole( 'checkbox' ).check();

		await expect(
			page.getByText( 'No Privacy Policy page is set' )
		).toBeVisible();
	} );

	test( 'appearance: pro fields are locked and the position toggle works', async ( {
		page,
		admin,
	} ) => {
		await admin.visitAdminPage(
			`${ HYVE_ADMIN }&nav=settings&sub=chat-appearance`
		);

		await expect(
			page.getByRole( 'heading', { name: 'Widget' } )
		).toBeVisible();
		await expect(
			page.getByText(
				'A custom name, icon and colors are part of Hyve Pro.'
			)
		).toBeVisible();
		await expect( page.getByLabel( 'Assistant name' ) ).toBeDisabled();

		// Position is a free control.
		await expect(
			page.getByRole( 'radio', { name: 'Left' } )
		).toBeVisible();
		await expect(
			page.getByRole( 'radio', { name: 'Right' } )
		).toBeVisible();
	} );

	test( 'provider: API key status flips to Unsaved while editing, model saves', async ( {
		page,
		admin,
	} ) => {
		const saves = [];
		await captureSettingsSaves( page, saves );

		await admin.visitAdminPage(
			`${ HYVE_ADMIN }&nav=settings&sub=ai-provider`
		);

		await expect(
			page.getByRole( 'heading', { name: 'OpenAI' } )
		).toBeVisible();

		// The dummy test key counts as connected until an API error is stored.
		await expect(
			page.getByText( 'Connected', { exact: true } )
		).toBeVisible();

		await page.getByLabel( 'API key' ).fill( 'sk_new_key' );
		await expect( page.getByText( 'Unsaved' ) ).toBeVisible();

		// Models OpenAI has retired are no longer offered.
		await expect(
			page.getByLabel( 'Model' ).locator( 'option[value="gpt-4.1-nano"]' )
		).toHaveCount( 0 );

		await page.getByLabel( 'Model' ).selectOption( 'gpt-5.4-mini' );
		await page.getByRole( 'button', { name: 'Save changes' } ).click();

		await expect( page.getByTestId( 'snackbar' ) ).toBeVisible();
		expect( saves[ 0 ]?.data?.api_key ).toBe( 'sk_new_key' );
		expect( saves[ 0 ]?.data?.chat_model ).toBe( 'gpt-5.4-mini' );
	} );

	test( 'provider: the similarity slider resets to its default', async ( {
		page,
		admin,
	} ) => {
		await admin.visitAdminPage(
			`${ HYVE_ADMIN }&nav=settings&sub=ai-provider`
		);

		const similarity = page
			.getByRole( 'slider', { name: 'Similarity threshold' } )
			.first();
		await expect( similarity ).toBeVisible();

		await similarity.fill( '0.8' );
		await page.getByRole( 'button', { name: 'Reset to defaults' } ).click();

		await expect( similarity ).toHaveValue( '0.4' );
	} );

	test( 'general: toggles save automatically', async ( { page, admin } ) => {
		const saves = [];
		await captureSettingsSaves( page, saves );

		await admin.visitAdminPage(
			`${ HYVE_ADMIN }&nav=settings&sub=general`
		);

		await expect(
			page.getByRole( 'heading', { name: 'Site integration' } )
		).toBeVisible();

		const telemetryRow = page
			.locator( '.hyve-next-field' )
			.filter( { hasText: 'Telemetry' } );

		await telemetryRow.getByRole( 'checkbox' ).check();

		await expect( page.getByTestId( 'snackbar' ) ).toBeVisible();
		expect( saves[ 0 ]?.data?.telemetry_enabled ).toBe( true );
	} );

	test( 'qdrant: connect form renders with its status chip', async ( {
		page,
		admin,
	} ) => {
		await admin.visitAdminPage( `${ HYVE_ADMIN }&nav=settings&sub=qdrant` );

		await expect(
			page.getByRole( 'heading', { name: 'Qdrant' } )
		).toBeVisible();
		await expect( page.getByText( 'Not connected' ) ).toBeVisible();
		await expect( page.getByLabel( 'Qdrant API key' ) ).toBeVisible();
		await expect( page.getByLabel( 'Qdrant endpoint' ) ).toBeVisible();
		await expect(
			page.getByRole( 'button', { name: 'Connect', exact: true } )
		).toBeVisible();
		await expect(
			page.getByRole( 'link', { name: /Learn more about Qdrant/ } )
		).toHaveAttribute(
			'href',
			'https://docs.themeisle.com/hyve/integrate-hyve-with-qdrant?utm_source=wpadmin&utm_medium=settings&utm_campaign=qdrant&utm_content=docshyveintegrate-hyve-with-qdrant'
		);
	} );

	test( 'qdrant: an endpoint beyond scheme, host and port is refused', async ( {
		page,
		admin,
	} ) => {
		await admin.visitAdminPage( `${ HYVE_ADMIN }&nav=settings&sub=qdrant` );

		await page.getByLabel( 'Qdrant API key' ).fill( 'dummy-qdrant-key' );
		// A trailing `?` used to move the appended :6333 into the query.
		await page
			.getByLabel( 'Qdrant endpoint' )
			.fill( 'http://127.0.0.1:8089/?' );
		await page
			.getByRole( 'button', { name: 'Connect', exact: true } )
			.click();

		await expect( page.getByTestId( 'snackbar' ) ).toContainText(
			'only a scheme, host and optional port'
		);
		await expect( page.getByText( 'Not connected' ) ).toBeVisible();
	} );

	test( 'qdrant: a failed connection shows a fixed message', async ( {
		page,
		admin,
	} ) => {
		await admin.visitAdminPage( `${ HYVE_ADMIN }&nav=settings&sub=qdrant` );

		await page.getByLabel( 'Qdrant API key' ).fill( 'dummy-qdrant-key' );
		// Nothing listens on port 9 in the container.
		await page.getByLabel( 'Qdrant endpoint' ).fill( 'http://127.0.0.1:9' );
		await page
			.getByRole( 'button', { name: 'Connect', exact: true } )
			.click();

		await expect( page.getByTestId( 'snackbar' ) ).toHaveText(
			'Hyve could not connect to Qdrant.'
		);
		await expect( page.getByText( 'Not connected' ) ).toBeVisible();
	} );

	test( 'qdrant: failed disconnect offers an explicit local exit', async ( {
		page,
		admin,
	} ) => {
		const attempts = [];
		await page.route(
			/.*(?:rest_route=%2Fhyve%2Fv1%2Fqdrant|\/wp-json\/hyve\/v1\/qdrant).*/,
			async ( route ) => {
				const request = route.request();
				let response = { status: true, migration: null };
				if ( request.method() === 'POST' ) {
					const body = request.postDataJSON();
					attempts.push( body );
					response = body.force
						? 'Qdrant deactivated.'
						: { error: 'Qdrant is unreachable.' };
				}
				await route.fulfill( {
					status: 200,
					contentType: 'application/json',
					body: JSON.stringify( response ),
				} );
			}
		);
		await admin.visitAdminPage( `${ HYVE_ADMIN }&nav=settings&sub=qdrant` );
		await page
			.getByRole( 'button', { name: 'Disconnect', exact: true } )
			.click();
		const modal = page.getByRole( 'dialog' );
		await expect(
			modal.getByRole( 'button', { name: 'Disconnect locally' } )
		).toBeHidden();
		await modal
			.getByRole( 'button', { name: 'Disconnect', exact: true } )
			.click();
		await expect(
			modal.getByText( /Data for this site stays in your Qdrant cluster/ )
		).toBeVisible();
		await modal
			.getByRole( 'button', { name: 'Disconnect locally' } )
			.click();
		await expect( modal ).toBeHidden();
		await expect(
			page.getByText( 'Not connected', { exact: true } )
		).toBeVisible();
		expect( attempts ).toHaveLength( 2 );
		expect( attempts[ 0 ] ).toEqual( { force: false } );
		expect( attempts[ 1 ] ).toEqual( { force: true } );
	} );

	test( 'api access: free plan sees the upsell and the curl example', async ( {
		page,
		admin,
	} ) => {
		await admin.visitAdminPage(
			`${ HYVE_ADMIN }&nav=settings&sub=api-access`
		);

		await expect(
			page.getByRole( 'heading', { name: 'API access' } )
		).toBeVisible();
		await expect( page.locator( '.hyve-next-code' ) ).toBeVisible();
		await expect(
			page.getByText( 'Search your Knowledge Base from anywhere' )
		).toBeVisible();
		await expect(
			page
				.locator( '.hyve-next-act__upsell' )
				.getByRole( 'link', { name: 'Upgrade to Pro' } )
		).toBeVisible();
	} );
} );
