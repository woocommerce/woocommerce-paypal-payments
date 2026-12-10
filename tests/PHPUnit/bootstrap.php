<?php
declare(strict_types=1);

define('TESTS_ROOT_DIR', dirname(__DIR__));
define('ROOT_DIR', dirname(TESTS_ROOT_DIR));

define('MINUTE_IN_SECONDS', 60);
define('HOUR_IN_SECONDS', 60 * MINUTE_IN_SECONDS);
define('DAY_IN_SECONDS', 24 * HOUR_IN_SECONDS);
define('WEEK_IN_SECONDS', 7 * DAY_IN_SECONDS);
define('MONTH_IN_SECONDS', 30 * DAY_IN_SECONDS);
define('YEAR_IN_SECONDS', 365 * DAY_IN_SECONDS);

require_once TESTS_ROOT_DIR . '/inc/wp_functions.php';
require_once ROOT_DIR . '/vendor/autoload.php';
require_once TESTS_ROOT_DIR . '/stubs/WC_Payment_Gateway.php';
require_once TESTS_ROOT_DIR . '/stubs/WC_Payment_Gateway_CC.php';
require_once TESTS_ROOT_DIR . '/stubs/WC_Ajax.php';
require_once TESTS_ROOT_DIR . '/stubs/WP_Http.php';
require_once TESTS_ROOT_DIR . '/stubs/WC_Checkout.php';
require_once TESTS_ROOT_DIR . '/stubs/WC_Cart.php';
require_once TESTS_ROOT_DIR . '/stubs/WC_Integration.php';
require_once TESTS_ROOT_DIR . '/stubs/WC_Session.php';
require_once TESTS_ROOT_DIR . '/stubs/WC_Session_Handler.php';
require_once TESTS_ROOT_DIR . '/stubs/Task.php';
require_once TESTS_ROOT_DIR . '/stubs/DefaultPaymentGateways.php';
require_once TESTS_ROOT_DIR . '/stubs/NoteTraits.php';
require_once TESTS_ROOT_DIR . '/stubs/Note.php';
require_once TESTS_ROOT_DIR . '/stubs/AbstractPaymentMethodType.php';
require_once TESTS_ROOT_DIR . '/stubs/ProductStatus.php';
require_once TESTS_ROOT_DIR . '/stubs/ProductType.php';
require_once TESTS_ROOT_DIR . '/stubs/WP_Error.php';
require_once TESTS_ROOT_DIR . '/stubs/WP_REST_Request.php';
require_once TESTS_ROOT_DIR . '/stubs/RouteException.php';
require_once TESTS_ROOT_DIR . '/stubs/WP_REST_Response.php';
require_once TESTS_ROOT_DIR . '/stubs/WP_REST_Controller.php';
require_once TESTS_ROOT_DIR . '/stubs/WC_REST_Controller.php';
require_once TESTS_ROOT_DIR . '/stubs/WC_Product.php';
require_once TESTS_ROOT_DIR . '/stubs/WC_Payment_Token.php';
require_once TESTS_ROOT_DIR . '/stubs/WC_Order_Item_Fee.php';
require_once TESTS_ROOT_DIR . '/stubs/WC_Order_Item_Shipping.php';
require_once TESTS_ROOT_DIR . '/stubs/WC_Coupon.php';
require_once TESTS_ROOT_DIR . '/stubs/WC_Discounts.php';
require_once TESTS_ROOT_DIR . '/stubs/WC_Countries.php';
require_once TESTS_ROOT_DIR . '/stubs/WC_Validation.php';
require_once TESTS_ROOT_DIR . '/stubs/AbilityDefinition.php';
require_once TESTS_ROOT_DIR . '/stubs/StepExporter.php';
require_once TESTS_ROOT_DIR . '/stubs/HasAlias.php';
require_once TESTS_ROOT_DIR . '/stubs/StepProcessor.php';
require_once TESTS_ROOT_DIR . '/stubs/StepProcessorResult.php';
require_once TESTS_ROOT_DIR . '/stubs/Step.php';
require_once TESTS_ROOT_DIR . '/stubs/WP_Post.php';
require_once TESTS_ROOT_DIR . '/stubs/WP_Screen.php';
require_once TESTS_ROOT_DIR . '/stubs/WP_Block_Template.php';
require_once TESTS_ROOT_DIR . '/stubs/WP_HTML_Tag_Processor.php';
require_once TESTS_ROOT_DIR . '/stubs/wp_parse_str.php';

Hamcrest\Util::registerGlobalFunctions();
