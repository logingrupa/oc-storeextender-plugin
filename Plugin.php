<?php namespace Logingrupa\StoreExtender;

// use App;
use Lang;
use Config;
use Omnipay\Omnipay;
use Event;
use Backend;
use Throwable;
use Illuminate\Support\Facades\Log;
use System\Classes\PluginBase;

// use Illuminate\Foundation\AliasLoader;

//Events
use Logingrupa\StoreExtender\Classes\Event\ExtendPaymentGateway;
use Logingrupa\StoreExtender\Classes\Event\ExtendMenuHandler;
use Logingrupa\StoreExtender\Classes\Event\Category\PrimeCategoryTreeHandler;
use Logingrupa\StoreExtender\Classes\Event\Offer\OfferPopularityHandler;
use Logingrupa\StoreExtender\Classes\Event\Offer\OfferSortingProvider;
use Logingrupa\StoreExtender\Classes\Event\Device\DeviceLayoutHandler;

//Offer events
use Logingrupa\StoreExtender\Classes\Event\Offer\ExtendOfferImportMetadata;
use Logingrupa\StoreExtender\Classes\Event\Offer\OfferDiscountImportSubscriber;

//User group events
use Logingrupa\StoreExtender\Classes\Event\UserGroup\ExtendUserGroupModel;
use Logingrupa\StoreExtender\Classes\Event\UserGroup\ExtendUserGroupController;

//User events
use Logingrupa\StoreExtender\Classes\Event\User\UserModelHandler;
use Logingrupa\StoreExtender\Classes\Event\User\ExtendUserController;
use Logingrupa\StoreExtender\Classes\Event\User\ExtendUserAddressRelationHandler;
use Logingrupa\StoreExtender\Classes\Event\User\ExtendUserPropertyFieldHandler;
use Logingrupa\StoreExtender\Classes\Event\User\RainLabRegistrationHandler;
use Logingrupa\StoreExtender\Classes\Event\User\UserAddressProfileHandler;
use Logingrupa\StoreExtender\Classes\Event\User\UserIpAddressHandler;
use Logingrupa\StoreExtender\Classes\Event\User\AccountCartIdentityHandler;
use Logingrupa\StoreExtender\Classes\Event\User\PhoneLoginHandler;

//Cart component events
use Logingrupa\StoreExtender\Classes\Event\Cart\CartComponentHandler;

use Logingrupa\StoreExtender\Classes\Event\Metapixel\MarginValueHandler;
use Logingrupa\StoreExtender\Classes\Event\GoogleAnalytics\PurchaseMarginValueHandler;
use Logingrupa\StoreExtender\Classes\Event\GoogleAnalytics\BrowserMarginValueHandler;
use Logingrupa\StoreExtender\Classes\Twig\OptionalTwigFunctionFallback;
use Logingrupa\StoreExtender\Classes\Event\Metapixel\GuestCheckoutIdentityHandler;

use Logingrupa\StoreExtender\Classes\Event\Import\PropertyImportGuardHandler;

//Color Family property slug pinning
use Logingrupa\StoreExtender\Classes\Event\Property\ColorFamilySlugHandler;
use Logingrupa\StoreExtender\Classes\Event\Cache\SatelliteCacheInvalidationHandler;
use Logingrupa\StoreExtender\Classes\Event\Queue\RequestMapResetHandler;
use Logingrupa\StoreExtender\Classes\Event\Image\WarmDerivativesOnAttach;
use Logingrupa\StoreExtender\Classes\Queue\WarmImageDerivatives;
use Logingrupa\StoreExtender\Classes\Event\Price\EqualOldPriceHandler;
use Logingrupa\StoreExtender\Classes\Event\Seo\SlugHistoryHandler;
use Logingrupa\StoreExtender\Classes\Event\Seo\LegacyUrlRedirectHandler;
use Logingrupa\StoreExtender\Classes\Event\Seo\StaticPageCacheKeyHandler;
use Logingrupa\StoreExtender\Classes\Event\Review\ReviewValidationHandler;

//CartPosition events
use Logingrupa\StoreExtender\Classes\Event\CartPosition\CartPositionItemHandler;

//Order position
use Logingrupa\StoreExtender\Classes\Event\OrderPosition\OrderPositionItemHandler;
use Logingrupa\StoreExtender\Classes\Event\Order\OrderCustomerCommentHandler;
use Logingrupa\StoreExtender\Classes\Event\Order\OrderPropertySecretHandler;
use Logingrupa\StoreExtender\Classes\Event\Order\CheckoutPaymentEligibilityHandler;
use Logingrupa\StoreExtender\Classes\Event\Order\CheckoutPasswordHandler;
use Logingrupa\StoreExtender\Classes\Event\Order\OrderUserPhoneHandler;
use Logingrupa\StoreExtender\Classes\Event\Order\OrderMailDataHandler;
use Logingrupa\StoreExtender\Classes\Event\Order\OrderPaidMailHandler;
use Logingrupa\StoreExtender\Classes\Event\Order\OrderPaymentChoiceMailHandler;
use Logingrupa\StoreExtender\Classes\Event\Order\OrderSubmitReplayHandler;
use Logingrupa\StoreExtender\Classes\Event\Order\OrderStockHoldHandler;
use Logingrupa\StoreExtender\Classes\Event\Order\OrderStockLockHandler;
use Logingrupa\StoreExtender\Classes\Event\Order\CanceledOrderStatusGuard;
use Logingrupa\StoreExtender\Classes\Event\Order\OrderAttributionHandler;
use Logingrupa\StoreExtender\Classes\Event\Order\ExtendOrderControllerAttribution;
use Logingrupa\StoreExtender\Classes\Event\AgentCommerce\PricingContextBridge;
use Logingrupa\StoreExtender\Classes\Event\AgentCommerce\ColorLookupBridge;
use Logingrupa\StoreExtender\Classes\Event\AgentCommerce\ShippingBridge;
use Logingrupa\StoreExtender\Classes\Event\AgentCommerce\CheckoutUrlBridge;
use Logingrupa\StoreExtender\Classes\Event\AgentCommerce\CollectionCatalogBridge;
use Logingrupa\StoreExtender\Classes\Event\AgentCommerce\HandoffBrandingBridge;
use Logingrupa\StoreExtender\Classes\Event\AgentCommerce\OfferPopularityBridge;
use Logingrupa\StoreExtender\Classes\Event\AgentCommerce\ProductContentBridge;
//Product events
use Logingrupa\StoreExtender\Classes\Event\Product\ExtendProductFieldsHandler as StoreExtenderExtendProductFieldsHandler;
use Logingrupa\StoreExtender\Classes\Event\Product\ProductModelHandler as StoreExtenderProductModelHandler;
use Logingrupa\StoreExtender\Classes\Event\Product\ExtendProductImport as StoreExtenderExtendProductImport;

//Currency rounding
use Logingrupa\StoreExtender\Classes\Event\Currency\ExtendCurrencyConversion;

//Settings multisite fallback
use Logingrupa\StoreExtender\Classes\Event\Settings\SettingsSiteFallbackHandler;

//Cart cookie identity
use Logingrupa\StoreExtender\Classes\Middleware\ClearShadowCartCookie;
use Logingrupa\StoreExtender\Classes\Middleware\DeviceVaryHeader;
use Logingrupa\StoreExtender\Classes\Middleware\LocaleDetectRedirectHeaders;
use Logingrupa\StoreExtender\Classes\Middleware\AiReferrerCaptureMiddleware;

//Registration surfaces boot() delegates to, one class per responsibility
use Logingrupa\StoreExtender\Classes\Registrar\PageLookupRegistrar;
use Logingrupa\StoreExtender\Classes\Registrar\PaymentRedirectRegistrar;
use Logingrupa\StoreExtender\Classes\Registrar\ShopaholicExtensionRegistrar;
use Logingrupa\StoreExtender\Classes\Registrar\ThemeDataRegistrar;
use Logingrupa\StoreExtender\Classes\StudentOffers\StudentOfferSectionResolver;

use Logingrupa\StoreExtender\Classes\Color\ColorSyncSchedule;

//Vite asset pipeline for migrated theme pages
use Logingrupa\StoreExtender\Classes\Helper\ColorFamilyHelper;
use Logingrupa\StoreExtender\Classes\Helper\DeviceHint;
use Logingrupa\StoreExtender\Classes\Helper\LocalizedMediaHelper;
use Logingrupa\StoreExtender\Classes\Helper\OfferImageHelper;
use Logingrupa\StoreExtender\Classes\Helper\OfferPicture;
use Logingrupa\StoreExtender\Classes\Helper\OfferRenderContext;
use Logingrupa\StoreExtender\Classes\Helper\BreadcrumbStructuredData;
use Logingrupa\StoreExtender\Classes\Helper\ProductCardLabelPrimer;
use Logingrupa\StoreExtender\Classes\Helper\ProductCardOfferPrimer;
use Logingrupa\StoreExtender\Classes\Helper\ProductOfferPrice;
use Logingrupa\StoreExtender\Classes\Helper\ProductStructuredData;
use Logingrupa\StoreExtender\Classes\Helper\SeoMetaText;
use Logingrupa\StoreExtender\Classes\Helper\SeoToolboxPageBinder;
use Logingrupa\StoreExtender\Classes\Helper\CanonicalPageSuffix;
use Logingrupa\StoreExtender\Classes\Helper\SiblingShopIdMap;
use Logingrupa\StoreExtender\Classes\Helper\SiblingShopSitemap;
use Logingrupa\StoreExtender\Classes\Helper\SearchOfferHelper;
use Logingrupa\StoreExtender\Classes\Helper\TextHighlighter;
use Logingrupa\StoreExtender\Classes\Helper\ViteAssetHelper;
use Logingrupa\StoreExtender\Classes\Helper\RainLabUserHelperFix;
use Logingrupa\StoreExtender\Classes\Helper\ThemeVariable;
use Logingrupa\StoreExtender\Classes\Helper\OrderPageData;
use Logingrupa\StoreExtender\Classes\Helper\OrderAttributionContext;
use Logingrupa\StoreExtender\Classes\Helper\UserAddressHelper;
use Logingrupa\StoreExtender\Classes\Helper\CheckoutStockHelper;
use Logingrupa\StoreExtender\Classes\Ajax\SafeAjaxResponse;

/**
 * StoreExtender Plugin Information File
 */
class Plugin extends PluginBase
{
    const MAIL_SALON_LEAD_MANAGER = 'logingrupa.storeextender::mail.salon_lead_manager';
    const MAIL_SALON_LEAD_APPLICANT = 'logingrupa.storeextender::mail.salon_lead_applicant';
    const MAIL_MD_RESERVATION_DELETED = 'logingrupa.storeextender::mail.md_reservation_deleted';
    const MAIL_MD_RESERVATION_REMINDER = 'logingrupa.storeextender::mail.md_reservation_reminder';

    const MAIL_ORDER_CREATED_USER = 'lovata.ordersshopaholic::mail.create_order_user';
    const MAIL_ORDER_CREATED_MANAGER = 'lovata.ordersshopaholic::mail.create_order_manager';
    const MAIL_ORDER_PAID_USER = 'logingrupa.storeextender::mail.order_paid_user';
    const MAIL_ORDER_PAID_MANAGER = 'logingrupa.storeextender::mail.order_paid_manager';
    const MAIL_ORDER_METHOD_CHANGED_USER = 'logingrupa.storeextender::mail.order_method_changed_user';
    const MAIL_ORDER_CANCELED_USER = 'logingrupa.storeextender::mail.order_canceled_user';
    const MAIL_ORDER_CANCELED_MANAGER = 'logingrupa.storeextender::mail.order_canceled_manager';
    const MAIL_ORDER_PAYMENT_REMINDER_USER = 'logingrupa.storeextender::mail.order_payment_reminder_user';

    public $require = ['Lovata.DiscountsShopaholic', 'Lovata.Toolbox', 'Lovata.Shopaholic', 'Lovata.OrdersShopaholic', 'Lovata.CampaignsShopaholic', 'Logingrupa.CustomXMLImportPricing', 'Logingrupa.RetrypaymentShopaholic', 'RainLab.User', 'RainLab.Pages'];

    /**
     * Returns information about this plugin.
     *
     * @return array
     */
    public function pluginDetails()
    {
        return [
            'name' => 'StoreExtender',
            'description' => 'No description provided yet...',
            'author' => 'Logingrupa',
            'icon' => 'icon-leaf'
        ];
    }

    /**
     * Register method, called when the plugin is first registered.
     *
     * @return void
     */
    public function register()
    {
        $this->registerConsoleCommand('storeextender.sqlimport', 'Logingrupa\StoreExtender\Console\SqlImportCommand');
        $this->registerConsoleCommand('storeextender.syncoffercolors', 'Logingrupa\StoreExtender\Console\SyncOfferColors');
        $this->registerConsoleCommand('storeextender.importthememessages', 'Logingrupa\StoreExtender\Console\ImportThemeMessages');
        $this->registerConsoleCommand('storeextender.verifyxmlimportsettings', 'Logingrupa\StoreExtender\Console\VerifyXmlImportSettings');
        $this->registerConsoleCommand('storeextender.warmofferthumbs', 'Logingrupa\StoreExtender\Console\WarmOfferThumbs');
        $this->registerConsoleCommand('storeextender.warmsiblingmaps', 'Logingrupa\StoreExtender\Console\WarmSiblingMaps');
        $this->registerConsoleCommand('storeextender.forgetsiblingmaps', 'Logingrupa\StoreExtender\Console\ForgetSiblingMaps');
        // Never scheduled and never called from a deploy: it rewrites every
        // catalogue URL, so it is run by hand, dry-run first.
        $this->registerConsoleCommand('storeextender.regenerateslugs', 'Logingrupa\StoreExtender\Console\RegenerateSlugs');
        $this->registerConsoleCommand('storeextender.purgeorderpropertysecrets', 'Logingrupa\StoreExtender\Console\PurgeOrderPropertySecrets');
        $this->registerConsoleCommand('storeextender.refreshpickuppoints', 'Logingrupa\StoreExtender\Console\RefreshPickupPoints');
        $this->registerConsoleCommand('storeextender.sendpaymentreminders', 'Logingrupa\StoreExtender\Console\SendPaymentReminders');
        $this->registerConsoleCommand('storeextender.parselegacyaddresses', 'Logingrupa\StoreExtender\Console\ParseLegacyAddressesCommand');
        $this->registerConsoleCommand('storeextender.verifyrelease', 'Logingrupa\StoreExtender\Console\VerifyRelease');
        $this->registerConsoleCommand('storeextender.seedstudentoffers', 'Logingrupa\StoreExtender\Console\SeedStudentOffers');

        // Toolbox RainLabUserHelper::findUserByEmail() calls a method RainLab.User 3.5.3
        // does not define. UserHelper resolves its inner helper through the container, so
        // binding the fixed subclass here reaches every caller, checkout included.
        $this->app->bind(\Lovata\Toolbox\Classes\Helper\Users\RainLabUserHelper::class, RainLabUserHelperFix::class);
        $this->app->scoped(OrderAttributionContext::class);

        // ajax() resolves the response class from the container on every call.
        \Larajax\Classes\AjaxResponse::registerCustomResponse(SafeAjaxResponse::class);

        // Extend `mail.manager` so every Mail::*() entry point routes through SafeMailer.
        // MUST use extend() not singleton(): Laravel's MailServiceProvider is a
        // DeferrableProvider, so it registers `mail.manager` lazily on first Mail call -
        // AFTER plugin register(). A singleton() rebind here gets clobbered when the
        // deferred provider finally registers. extend() accumulates regardless of
        // registration order and runs on resolve, after the original binding is built.
        $this->app->extend('mail.manager', function ($obOriginal, $app) {
            $this->app['events']->dispatch('mailer.beforeRegister', [$this]);
            $obManager = new \Logingrupa\StoreExtender\Classes\Mail\SafeMailManager($app);
            $this->app['events']->dispatch('mailer.register', [$this, $obManager]);
            return $obManager;
        });
    }

    /**
     * Boot method, called right before the request route.
     */
    public function boot()
    {
        // lang/<locale>/validation.php supplies validation.attributes for the user
        // fields, so every validator names them in the shopper's language. Plugin
        // namespaces cannot override the core validation group; a loader path can.
        Lang::getLoader()->addPath(__DIR__ . '/lang');

        // A duplicate shopaholic_cart_id cookie (stale longer-path shadow)
        // makes CartProcessor mint a fresh cart per request: adds succeed
        // into throwaway carts while the header/sidebar read empty ones.
        // Frontend only - the backend never resolves a guest cart.
        \Cms\Classes\CmsController::extend(function ($obController) {
            $obController->middleware(ClearShadowCartCookie::class);
            $obController->middleware(DeviceVaryHeader::class);
            $obController->middleware(LocaleDetectRedirectHeaders::class);
            $obController->middleware(AiReferrerCaptureMiddleware::class);
        });

        $factory = Omnipay::getFactory();
        $factory->register('PayPal_Express');
        // Register ServiceProviders
        // App::register('\NikKanetiya\LaravelColorPalette\ColorPaletteServiceProvider');

        // Register aliases
        // $alias = AliasLoader::getInstance();
        // $alias->alias('ColorPalette', 'NikKanetiya\LaravelColorPalette\ColorPaletteFacade');
        // Extend ThemeData/MLThemeData with dropdown option methods needed by theme
        // customization form. Hooks into form field building to guarantee methods exist
        // on whichever model class the form is using at render time.
        $this->shareMailBrandLogo();
        ThemeDataRegistrar::extendThemeDataDropdownMethods();
        ThemeDataRegistrar::extendThemeOptionsController();
        PageLookupRegistrar::registerProductPageLookupType();
        PageLookupRegistrar::registerSlugPageLookupTypes();

        ShopaholicExtensionRegistrar::extendShopaholicProductsController();
        ShopaholicExtensionRegistrar::extendShopaholicOffersController();
        ShopaholicExtensionRegistrar::extendShopaholicProductModel();
        ShopaholicExtensionRegistrar::extendShopaholicOfferModel();
        ShopaholicExtensionRegistrar::extendItemEagerLoading();
        ShopaholicExtensionRegistrar::extendCategoryChildrenMapReset();
        ShopaholicExtensionRegistrar::extendProductOfferMapReset();
        Event::subscribe(RequestMapResetHandler::class);
        ShopaholicExtensionRegistrar::extendXMLImporter();
        ShopaholicExtensionRegistrar::extendShopaholicOrderModel();
        ShopaholicExtensionRegistrar::extendShopaholicPaymentMethodModel();
        Event::subscribe(ExtendPaymentGateway::class);
        Event::subscribe(ExtendMenuHandler::class);
        //Offer events: PASS 1 metadata + discount steps. The PASS 2 price
        //pipeline moved to Logingrupa.CustomXMLImportPricing; the discount
        //steps hang on its after_vat/after_factor hooks (03-migration.md C.4).
        Event::subscribe(ExtendOfferImportMetadata::class);
        Event::subscribe(OfferDiscountImportSubscriber::class);
        //User group events
        Event::subscribe(ExtendUserGroupModel::class);
        Event::subscribe(ExtendUserGroupController::class);
        Event::subscribe(UserModelHandler::class);
        //User events
        Event::subscribe(ExtendUserController::class);
        Event::subscribe(ExtendUserAddressRelationHandler::class);
        Event::subscribe(ExtendUserPropertyFieldHandler::class);
        Event::subscribe(RainLabRegistrationHandler::class);
        Event::subscribe(UserAddressProfileHandler::class);
        Event::subscribe(UserIpAddressHandler::class);
        //Account contact fields onto the cart row at login, registration and logout,
        //so a signed-out visitor keeps the checkout prefill and the Meta identity
        Event::subscribe(AccountCartIdentityHandler::class);
        //Login form accepts a phone number in the email field (checkout "log in" offer)
        Event::subscribe(PhoneLoginHandler::class);
        //Cart component events
        Event::subscribe(CartComponentHandler::class);
        //Meta Purchase value = margin (order total minus izpl cost), via
        //Metapixel's before_dispatch payload hook - restores the v1 rule
        Event::subscribe(MarginValueHandler::class);
        //GA4 purchase value = margin, through the same MarginValueHandler math
        Event::subscribe(PurchaseMarginValueHandler::class);
        //GA4 browser funnel value = margin, through the same MarginValueHandler math
        Event::subscribe(BrowserMarginValueHandler::class);
        //Fail-open Twig fallback when optional analytics functions are unavailable on CMS pages
        Event::subscribe(OptionalTwigFunctionFallback::class);
        //Guest identity for Meta from the checkout fields on the cart row;
        //logged-in accounts stay with Metapixel's own AccountIdentityHandler
        Event::subscribe(GuestCheckoutIdentityHandler::class);
        //1C import must never write or delete property links again: freezes
        //the element's links against PropertiesShopaholic's beforeImport wipe
        Event::subscribe(PropertyImportGuardHandler::class);
        //Color Family values keep the stable family slug from families.json,
        //so a display-name rename never moves URLs or filter cache keys
        Event::subscribe(ColorFamilySlugHandler::class);
        //Satellite rows (prices, property links, files, seo params) clear
        //their owner's item cache - the toolbox unchanged-save guard means
        //the parent save no longer does it for them
        Event::subscribe(SatelliteCacheInvalidationHandler::class);
        Event::subscribe(EqualOldPriceHandler::class);
        Event::subscribe(SlugHistoryHandler::class);
        Event::subscribe(LegacyUrlRedirectHandler::class);
        Event::subscribe(StaticPageCacheKeyHandler::class);
        Event::subscribe(ReviewValidationHandler::class);
        //CartPosition events
        Event::subscribe(CartPositionItemHandler::class);
        //Order position
        Event::subscribe(OrderPositionItemHandler::class);

        // Keeps raw checkout credentials out of the order property snapshot.
        Event::subscribe(OrderPropertySecretHandler::class);
        // Trims/caps customer comments and omits blank keys across checkout and backend saves.
        Event::subscribe(OrderCustomerCommentHandler::class);
        // Server-side payment eligibility and authoritative out_of_stock flag before user/order creation.
        Event::subscribe(CheckoutPaymentEligibilityHandler::class);
        // Its generated password reaches order.property; OrderPropertySecretHandler strips it.
        Event::subscribe(CheckoutPasswordHandler::class);
        Event::subscribe(OrderUserPhoneHandler::class);
        Event::subscribe(OrderMailDataHandler::class);
        Event::subscribe(OrderPaidMailHandler::class);
        Event::subscribe(OrderPaymentChoiceMailHandler::class);
        Event::subscribe(OrderSubmitReplayHandler::class);
        Event::subscribe(CanceledOrderStatusGuard::class);
        Event::subscribe(OrderStockLockHandler::class);
        Event::subscribe(OrderStockHoldHandler::class);
        Event::subscribe(OrderAttributionHandler::class);
        Event::subscribe(ExtendOrderControllerAttribution::class);
        Event::subscribe(PricingContextBridge::class);
        Event::subscribe(ColorLookupBridge::class);
        Event::subscribe(ShippingBridge::class);
        Event::subscribe(CheckoutUrlBridge::class);
        Event::subscribe(CollectionCatalogBridge::class);
        Event::subscribe(OfferPopularityBridge::class);
        Event::subscribe(HandoffBrandingBridge::class);
        Event::subscribe(ProductContentBridge::class);
        //Offer sorting by popularity and by name
        Event::subscribe(OfferSortingProvider::class);

        //Offer popularity scoring: add to cart and order creation
        Event::subscribe(OfferPopularityHandler::class);

        //Shopaholic settings fallback to primary site values on sites without own record
        Event::subscribe(SettingsSiteFallbackHandler::class);

        //Product events: extend backend fields and model
        Event::subscribe(StoreExtenderExtendProductFieldsHandler::class);
        Event::subscribe(StoreExtenderProductModelHandler::class);
        Event::subscribe(StoreExtenderExtendProductImport::class);

        //A picture the 1C import attaches or re-attaches between deploys warms
        //its own derivatives: one queued job per offer or product picture. The
        //import grows no step, and the phone hero slide is never resized inside
        //a visitor's request. In boot() and not register(), because the
        //dispatcher has to exist before a listener can attach to it.
        //The dispatch acquires a cache lock and pushes to redis, both of
        //which throw on an outage, and Eloquent fires `saved` with no catch:
        //without the boundary below a queue hiccup would abort the import row
        //or the backend save that attached the picture.
        //A re-save that wrote nothing dispatches nothing: `saved` fires before
        //syncOriginal(), so isDirty() still says what this save wrote.
        Event::listen('eloquent.saved: System\Models\File', function ($obFile) {
            if (!WarmDerivativesOnAttach::isWatched($obFile) || !$obFile->isDirty()) {
                return;
            }
            try {
                WarmImageDerivatives::dispatch((int) $obFile->id);
            } catch (Throwable $obException) {
                Log::warning(sprintf(
                    'warm-image-derivatives: dispatch for file %d failed, the picture stays cold: %s',
                    (int) $obFile->id,
                    $obException->getMessage()
                ));
            }
        });

        //Currency rounding for NOK, SEK, DKK
        ExtendCurrencyConversion::swapCurrencyHelper();
        PrimeCategoryTreeHandler::primeOnPageDisplay();

        //Phone layout branch: the product page loads the lean layout on a phone
        DeviceLayoutHandler::switchLayoutOnPageDisplay();

        //Extend currency form to allow more decimal places in rate field
        ShopaholicExtensionRegistrar::extendShopaholicCurrenciesController();

        //Auto-link products to target Tax entries during import: MOVED to
        //Logingrupa.CustomXMLImportPricing (ProductTaxAutoLinkHandler) - it
        //consumes exclusively moved settings keys (00-context.md Amendment 4).

        //Redirect to order checkout page instead of homepage after payment cancel/return
        PaymentRedirectRegistrar::addPaymentGatewayRedirectListeners();
    }

    /**
     * Registers any front-end components implemented in this plugin.
     *
     * @return array
     */
    public function registerComponents()
    {
        // return []; // Remove this line to activate

        return [
            'Logingrupa\Storeextender\Components\CustomProductPage' => 'CustomProductPage',
            'Logingrupa\Storeextender\Components\LazyPromoBlockLoader' => 'LazyPromoBlockLoader',
            'Logingrupa\Storeextender\Components\OfferSheet' => 'OfferSheet',
            'Logingrupa\Storeextender\Components\UserPhoneCheck' => 'UserPhoneCheck',
        ];
    }

    /**
     * Register scheduled tasks
     * @param \Illuminate\Console\Scheduling\Schedule $obSchedule
     */
    public function registerSchedule($obSchedule)
    {
        // Once a day before the shop opens. Colors move only after a manual
        // curation on nailolab, and that host sleeps between requests, so an
        // hourly poll mostly paid to wake it for a 304. The ColorSync settings
        // page runs the same command on demand when a change cannot wait.
        // Each shop runs it at its own minute, see ColorSyncSchedule.
        $obSchedule->command('storeextender:sync-offer-colors')->dailyAt(ColorSyncSchedule::time())->timezone('Europe/Riga');

        // Carrier pickup point feeds change a few times a month: one pull before the shop day
        // keeps the checkout from fetching a 1.3 MB feed inside a customer request.
        $obSchedule->command('storeextender:refresh-pickup-points')->dailyAt('04:10');

        // Unpaid online orders get a reminder an hour and a day after the order.
        $obSchedule->command('storeextender:send-payment-reminders')->everyTenMinutes()->withoutOverlapping();

        // Both sibling readers are cache-only, so this is the RETRY interval
        // after a failed fetch, not a recovery guarantee: repeated failures
        // keep a shop without cross-domain alternates for as long as they last.
        // Ten minutes is what gives the id map's 5-minute failure TTL a purpose
        // instead of a near-hour blank window. The freshness lease keeps the
        // steady state at one cache read per sibling, so the fetch still happens
        // about hourly. The lock expiry is explicit so a killed process cannot
        // wedge every later tick; --status is how to check the schedule runs.
        $obSchedule->command('storeextender:warm-sibling-maps')->everyTenMinutes()->withoutOverlapping(15);
    }

    /**
     * Register the order mail partials. The codes are new on purpose: .lt and .no carry
     * hand-edited custom rows for the old product, orderSummary, buttons and bankdetails
     * codes, and a custom DB row always beats the view file.
     *
     * @return array
     */
    public function registerMailPartials()
    {
        return [
            'orderMailBody' => 'logingrupa.storeextender::mail.order-mail-body',
            'orderMailItems' => 'logingrupa.storeextender::mail.order-mail-items',
            'orderMailBank' => 'logingrupa.storeextender::mail.order-mail-bank',
            'orderMailButton' => 'logingrupa.storeextender::mail.order-mail-button',
        ];
    }

    /**
     * Points the RainLab.User password recovery mail at our own view so October can
     * resolve a localized variant next to it (views/mail/<locale>/recover_password.htm).
     * RainLab ships one English view and October only looks for locale variants beside
     * the registered view, so the shop must own the registration to own the locales.
     *
     * Registrations merge left to right, so the later plugin owns the code. RainLab.User
     * sits in $require, so this plugin always sorts after it.
     *
     * Note: a DB row with code='user:recover_password' in system_mail_templates takes
     * precedence over this file and is never localized from views.
     *
     * The two order mails carry Lovata codes on purpose: Lovata.OrdersShopaholic sends
     * those codes and registers them with a description, not a view path, so
     * MailTemplate::findOrMakeTemplate() finds no view and the mail dies the moment the
     * shop's hand-written database row is gone. Pointing the codes at our views makes the
     * three shops render one template from git instead of three drifting rows.
     *
     * @return array
     */
    public function registerMailTemplates()
    {
        return [
            'user:recover_password' => 'logingrupa.storeextender::mail.recover_password',
            self::MAIL_ORDER_CREATED_USER => 'logingrupa.storeextender::mail.create_order_user',
            self::MAIL_ORDER_CREATED_MANAGER => 'logingrupa.storeextender::mail.create_order_manager',
            self::MAIL_ORDER_PAID_USER => self::MAIL_ORDER_PAID_USER,
            self::MAIL_ORDER_PAID_MANAGER => self::MAIL_ORDER_PAID_MANAGER,
            self::MAIL_ORDER_METHOD_CHANGED_USER => self::MAIL_ORDER_METHOD_CHANGED_USER,
            self::MAIL_ORDER_CANCELED_USER => self::MAIL_ORDER_CANCELED_USER,
            self::MAIL_ORDER_CANCELED_MANAGER => self::MAIL_ORDER_CANCELED_MANAGER,
            self::MAIL_ORDER_PAYMENT_REMINDER_USER => self::MAIL_ORDER_PAYMENT_REMINDER_USER,
            self::MAIL_SALON_LEAD_MANAGER => self::MAIL_SALON_LEAD_MANAGER,
            self::MAIL_SALON_LEAD_APPLICANT => self::MAIL_SALON_LEAD_APPLICANT,
            self::MAIL_MD_RESERVATION_DELETED => self::MAIL_MD_RESERVATION_DELETED,
            self::MAIL_MD_RESERVATION_REMINDER => self::MAIL_MD_RESERVATION_REMINDER,
        ];
    }

    /**
     * Registers any back-end permissions used by this plugin.
     *
     * @return array
     */
    public function registerPermissions()
    {
        return [
            'logingrupa.storeextender.color_sync' => [
                'tab' => 'logingrupa.storeextender::lang.color_sync.permission_tab',
                'label' => 'logingrupa.storeextender::lang.color_sync.permission_label',
            ],
            'logingrupa.storeextender.settings' => [
                'tab' => 'logingrupa.storeextender::lang.color_sync.permission_tab',
                'label' => 'logingrupa.storeextender::lang.settings.permission_label',
            ],
        ];
    }

    /**
     * Share the mail logo URL and its link with every view.
     *
     * The mail header partial is a database row shared by all shops, so it cannot hold an
     * absolute host or a theme directory name. The mailer Twig environment reads shared
     * view variables, the same way the mail layout reads appName.
     */
    protected function shareMailBrandLogo()
    {
        $this->callAfterResolving('view', function ($obView) {
            $sAppURL = rtrim((string) Config::get('app.url'), '/');
            $sThemeDir = (string) Config::get('cms.active_theme');

            $obView->share('brandLogoLink', $sAppURL);
            $obView->share('brandLogoUrl', $sAppURL.'/themes/'.$sThemeDir.'/assets/images/logo.png');
        });
    }

    /**
     * Registers back-end settings pages for this plugin.
     *
     * @return array
     */
    public function registerSettings()
    {
        return [
            'color_sync' => [
                'label' => 'logingrupa.storeextender::lang.color_sync.label',
                'description' => 'logingrupa.storeextender::lang.color_sync.description',
                'category' => 'lovata.shopaholic::lang.tab.settings',
                'icon' => 'icon-paint-brush',
                'url' => Backend::url('logingrupa/storeextender/colorsync'),
                'order' => 520,
                'permissions' => ['logingrupa.storeextender.color_sync'],
            ],
            'storefront' => [
                'label' => 'logingrupa.storeextender::lang.settings.label',
                'description' => 'logingrupa.storeextender::lang.settings.description',
                'category' => 'lovata.shopaholic::lang.tab.settings',
                'icon' => 'icon-shopping-basket',
                'class' => \Logingrupa\StoreExtender\Models\Settings::class,
                'order' => 530,
                'permissions' => ['logingrupa.storeextender.settings'],
            ],
        ];
    }

    /**
     * Registers back-end navigation items for this plugin.
     *
     * @return array
     */
    public function registerNavigation()
    {
        // return []; // Remove this line to activate

        return [
            'storeextender' => [
                'label' => 'Edit frontend',
                'url' => Backend::url('cms/themeoptions/update/logingrupa-naisstore'),
                'icon' => 'icon-laptop',
                'permissions' => ['logingrupa.storeextender.*'],
                'order' => 500,
            ],
        ];
    }

    public function registerMarkupTags()
    {
        return [
            'filters' => [
                // A global function, i.e str_plural()
                'plural' => 'str_plural',
                'highlight' => [TextHighlighter::class, 'highlight'],
                // A local method, i.e $this->makeTextAllCaps()
                'uppercase' => [$this, 'makeTextAllCaps'],
                // Currency-aware price formatting (e.g., "225,-" for NOK)
                'currency_price' => [ExtendCurrencyConversion::class, 'formatPrice'],
                // Banner artwork uploaded per language ("...-lv.jpg", "-ru.jpg"):
                // serve the file that matches the locale being read
                'localized_media' => [LocalizedMediaHelper::class, 'localize'],
                // Description metas: MightySeo text as plain text capped at 160 characters
                'seo_meta_text' => [SeoMetaText::class, 'fromSeoValue'],
            ],
            'functions' => [

                // Using an inline closure
                'helloWorld' => function () {
                    return 'Hello World!';
                },
                // Script/style tags for a Vite entry built into the active theme
                'vite_entry' => [ViteAssetHelper::class, 'renderEntry'],
                // A CSS-only Vite entry (a .scss rollup input) as a stylesheet link
                'vite_style' => [ViteAssetHelper::class, 'renderStyle'],
                // Sized offer image derivatives - the ONLY way a template is
                // allowed to size an offer picture, so the sizes stay in one place
                'offer_swatch_src' => [OfferImageHelper::class, 'swatch'],
                'offer_preview_src' => [OfferImageHelper::class, 'preview'],
                'offer_hero_src' => [OfferImageHelper::class, 'hero'],
                // The same hero URL, but only when the derivative already
                // exists: a template that renders hundreds of labels may not
                // pay a resize per picture
                'offer_hero_warm_src' => [OfferImageHelper::class, 'heroIfWarm'],
                // The phone hero crop, 780x680: the three eager phone hero
                // slides ask for this one and may pay a resize for it
                'offer_hero_phone_src' => [OfferImageHelper::class, 'heroPhone'],
                // The same phone URL as a lookup only, for the label list: the
                // rest window can render 218 rows and may not pay a resize per
                // picture, so a cold shade gets an empty string
                'offer_hero_phone_warm_src' => [OfferImageHelper::class, 'heroPhoneIfWarm'],
                // The picture a product page shows for a shade: a lone shade
                // without one shows the product photo
                'offer_picture' => [OfferPicture::class, 'resolve'],
                // Which offer a product-card fragment renders - decided in ONE
                // place, because one batched response renders many offers and
                // request state cannot answer that question for a single render
                'offer_render_context' => [OfferRenderContext::class, 'resolve'],
                // schema.org Product JSON for the product page: offers only
                // when a sellable offer exists, ratings only from real reviews
                'product_json_ld' => [ProductStructuredData::class, 'render'],
                // Amount and currency of an offer a shopper can buy, null when none
                // or when the offer has a content gap (logged): the head metas read
                // what the JSON-LD Offer reads
                'product_offer_price' => [ProductOfferPrice::class, 'resolveForTwig'],
                // schema.org BreadcrumbList JSON for the product page: Home
                // first, then the crumbs the page built, root category to product
                'breadcrumb_json_ld' => [BreadcrumbStructuredData::class, 'render'],
                // The layout's SeoToolbox reading the page params of a named page
                // code: both product pages read the 'product' row, the only one
                // MightySeo holds for them
                'seo_toolbox_for_page' => [SeoToolboxPageBinder::class, 'bind'],
                // Cross-domain hreflang: does the other shop list this URL
                // in its sitemap; fails closed when the sitemap is unreadable.
                // Still the answer for static pages, which carry no 1C id and
                // whose path guess is correct
                'shop_has_url' => [SiblingShopSitemap::class, 'hasUrl'],
                // Cross-domain hreflang for catalogue rows: the sibling's URL
                // for the SAME 1C id, so a shop whose slugs are in its own
                // language still pairs. Null when the row has no external_id
                // or the sibling does not carry it
                'shop_sibling_url' => [SiblingShopIdMap::class, 'siblingUrl'],
                // A paginated list URL names itself, so page 2 stops declaring
                // itself a duplicate of page 1. Page 1 and an invalid value
                // give the empty string, which is the clean canonical
                'canonical_page_suffix' => [CanonicalPageSuffix::class, 'get'],
                // Color Family storefront queries: the ?color= offer filter
                // and the search-sheet family pill row
                'color_family_offer_filter' => [ColorFamilyHelper::class, 'filterOfferIds'],
                'color_family_list' => [ColorFamilyHelper::class, 'familyList'],
                // Catalog search grid: offers matching the query directly
                // plus every offer of a matching product
                'search_offer_filter' => [SearchOfferHelper::class, 'searchOfferIds'],
                // A card list builds what each card reads, its labels and the offer
                // it shows, in one batch per store
                'prime_cards' => fn ($obProductList) => ProductCardOfferPrimer::prime(ProductCardLabelPrimer::prime($obProductList)),
                'theme_var' => [ThemeVariable::class, 'get'],
                // Picks the phone header on every layout; never selects data
                'is_phone' => [DeviceHint::class, 'isMobile'],
                // DB-driven /online-student-offers sections from ThemeData + CouponGroups
                'student_offer_sections' => [StudentOfferSectionResolver::class, 'resolveForActiveTheme'],
                // Order page: where the order stands with its payment, and the bank details
                'order_payment_state' => [OrderPageData::class, 'paymentState'],
                'order_bank_details' => [OrderPageData::class, 'bankDetails'],
                'order_proforma_data' => [OrderPageData::class, 'proformaData'],
                'order_shipping_lines' => [OrderPageData::class, 'shippingLines'],
                // Saved Shopaholic UserAddress rows (shipping + billing) for My Account and Checkout
                'user_saved_addresses' => [UserAddressHelper::class, 'getCheckoutAddresses'],
                // Authoritative cart overstock check shared by checkout UI and order validation
                'cart_is_overstock' => [CheckoutStockHelper::class, 'isCartOverstock'],
            ]
        ];
    }

    public function makeTextAllCaps($text)
    {
        return strtoupper($text);
    }

    public function registerFormWidgets()
    {
        return [
            'Logingrupa\Storeextender\FormWidgets\VideoFormWidget' => 'VideoFormWidget',
        ];
    }

}
