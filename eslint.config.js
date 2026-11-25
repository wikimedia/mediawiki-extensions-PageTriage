'use strict';

const { defineConfig, globalIgnores } = require( 'eslint/config' );
const wikimedia = require( 'eslint-config-wikimedia/flat' );

// Directories with their own config, which other configs don't apply to.
// These were directories with `"root": true` in .eslintrc.json.
const rootDirs = {
	modules: [ 'modules/**' ],
	tests: [ 'tests/**' ],
	selenium: [ 'tests/selenium/**' ]
};

// Shared by modules and tests (was modules/.eslintrc.json)
const modulesConfig = {
	extends: [ wikimedia( 'client', 'jquery', 'mediawiki', 'jest' ) ],
	languageOptions: {
		globals: {
			Backbone: 'readonly',
			_: 'readonly',
			moment: 'readonly'
		}
	},
	rules: {
		'no-jquery/no-global-selector': 'off'
	}
};

module.exports = defineConfig( [
	globalIgnores( [
		// Upstream code
		'modules/external/',

		// Build
		'vendor/',
		'coverage/',

		// Language files written automatically by TranslateWiki
		'**/i18n/**/*.json',
		'!**/i18n/**/en.json',
		'!**/i18n/**/qqq.json'
	] ),

	// jest.config.js, etc.
	{
		ignores: Object.values( rootDirs ).flat(),
		extends: [ wikimedia( 'server' ) ]
	},

	// Code which runs in MediaWiki
	{
		files: rootDirs.modules,
		...modulesConfig
	},

	// Tests
	{
		files: rootDirs.tests,
		ignores: rootDirs.selenium,
		...modulesConfig
	},
	{
		files: rootDirs.tests,
		ignores: rootDirs.selenium,
		rules: {
			'compat/compat': 'off'
		}
	},
	{
		files: [ 'modules/**/*.vue', 'tests/**/*.vue' ],
		ignores: rootDirs.selenium,
		rules: {
			'max-len': 'off'
		}
	},
	{
		files: rootDirs.selenium,
		extends: [ wikimedia( 'selenium' ) ],
		languageOptions: {
			ecmaVersion: 2021,
			sourceType: 'module',
			globals: {
				mw: 'readonly'
			}
		}
	}
] );
