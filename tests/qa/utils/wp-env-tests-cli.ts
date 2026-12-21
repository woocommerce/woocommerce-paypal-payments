/**
 * External dependencies
 */
import { WpEnvCli } from '@inpsyde/playwright-utils/build';

/**
 * Runs WP-CLI on the wp-env tests site, which the tests open.
 * pw-utils WpEnvCli always targets the development site ('cli').
 * Remove once pw-utils can select the wp-env container.
 */
export class WpEnvTestsCli extends WpEnvCli {
	protected commandPrefix = 'npx wp-env run tests-cli bash -c "';
}
