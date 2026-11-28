const { setActivePinia, createPinia } = require( 'pinia' );

describe( 'settings store sort order', () => {
	let settings;
	let saveOptionSpy;
	let storedParams;
	const originalGetParamValue = mw.util.getParamValue;
	const originalConfigGet = mw.config.get;
	const originalOptionsGet = mw.user.options.get;
	const originalIsNamed = mw.user.isNamed;

	/**
	 * Simulate a page load: a fresh store reading the stored filter options
	 *
	 * @return {Object} settings store
	 */
	function loadStore() {
		const { useSettingsStore } = require( '../../../../modules/ext.pageTriage.newPagesFeed/stores/settings.js' );
		setActivePinia( createPinia() );
		return useSettingsStore();
	}

	beforeEach( () => {
		storedParams = null;
		mw.config.get = jest.fn( ( key, fallback ) => {
			switch ( key ) {
				case 'wgPageTriageDraftNamespaceId':
					return 118;
				case 'wgNamespaceIds':
					return { draft: 118 };
				default:
					return fallback;
			}
		} );
		mw.user.options.get = jest.fn( ( key, fallback ) => {
			switch ( key ) {
				case 'timecorrection':
					return 'ZoneInfo|0|UTC';
				case 'userjs-NewPagesFeedFilterOptions':
					return storedParams;
				default:
					return fallback || null;
			}
		} );
		mw.user.options.set = jest.fn( ( key, value ) => {
			if ( key === 'userjs-NewPagesFeedFilterOptions' ) {
				storedParams = value;
			}
		} );
		mw.user.isNamed = jest.fn().mockReturnValue( true );
		mw.storage.set = jest.fn();
		saveOptionSpy = jest.spyOn( mw.Api.prototype, 'saveOption' ).mockResolvedValue( true );
		mw.util.getParamValue = jest.fn().mockReturnValue( null );

		settings = loadStore();
	} );

	afterEach( () => {
		mw.util.getParamValue = originalGetParamValue;
		mw.config.get = originalConfigGet;
		mw.user.options.get = originalOptionsGet;
		mw.user.isNamed = originalIsNamed;
		saveOptionSpy.mockRestore();
	} );

	it( 'keeps the default NPP sort order when none is stored yet (T365099)', () => {
		settings.loadApiParams();

		expect( settings.immediate.nppSortDir ).toBe( 'newestfirst' );
		expect( settings.params.dir ).toBe( 'newestfirst' );
	} );

	it( 'restores a stored NPP sort order on page load', () => {
		settings.updateImmediate( 'nppSortDir', 'oldestfirst' );

		settings = loadStore();
		settings.loadApiParams();

		expect( settings.immediate.nppSortDir ).toBe( 'oldestfirst' );
		expect( settings.params.dir ).toBe( 'oldestfirst' );
	} );

	it( 'restores a stored AFC sort order on page load', () => {
		settings.updateImmediate( 'queueMode', 'afc' );
		settings.updateImmediate( 'afcSort', 'oldestreview' );

		settings = loadStore();
		settings.loadApiParams();

		expect( settings.immediate.queueMode ).toBe( 'afc' );
		expect( settings.immediate.afcSort ).toBe( 'oldestreview' );
		expect( settings.params.dir ).toBe( 'oldestreview' );
	} );
} );
