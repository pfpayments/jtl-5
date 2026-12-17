<?php declare(strict_types=1);

namespace Plugin\jtl_postfinancecheckout;

use JTL\Checkout\Nummern;
use JTL\Link\LinkInterface;
use JTL\Plugin\Data\Localization;
use JTL\Plugin\Helper;
use JTL\Plugin\Helper as PluginHelper;
use JTL\Shop;
use PostFinanceCheckout\Sdk\ApiClient;

/**
 * Class PostFinanceCheckoutHelper
 * @package Plugin\jtl_postfinancecheckout
 */
class PostFinanceCheckoutHelper extends Helper
{
    const EN_ISO3 = 'eng';
    const DE_ISO3 = 'ger';
    const IT_ISO3 = 'ita';
    const FR_ISO3 = 'fre';

    // The shop renders session alerts at the top of the content area, which on a long
    // page (the start page above all) sits below the fold. A redirect that carries a
    // message appends this so the browser scrolls to it.
    const ALERT_ANCHOR = '#alert-list';

    const PAYMENT_METHOD_PREFIX = 'postfinancecheckout_payment';
    const USER_ID = 'jtl_postfinancecheckout_user_id';
    const SPACE_ID = 'jtl_postfinancecheckout_space_id';
    const APPLICATION_KEY = 'jtl_postfinancecheckout_application_key';
    const SPACE_VIEW_ID = 'jtl_postfinancecheckout_space_view_id';
    const SEND_AUTHORIZATION_EMAIL = 'jtl_postfinancecheckout_send_authorization_email';
    const SEND_FULFILL_EMAIL = 'jtl_postfinancecheckout_send_fulfill_email';
    const SEND_CONFIRMATION_EMAIL = 'jtl_postfinancecheckout_send_confirmation_email';
    const PREVENT_FROM_DUPLICATED_ORDERS = 'jtl_postfinancecheckout_prevent_from_duplicated_orders';
    const INTEGRATION_TYPE = 'jtl_postfinancecheckout_integration_type';
    const INTEGRATION_TYPE_PAYMENT_PAGE = 'payment_page';
    const GDPR_MODE = 'jtl_postfinancecheckout_gdpr_mode';


    const PAYMENT_METHOD_CONFIGURATION = 'PaymentMethodConfiguration';
    const REFUND = 'Refund';
    const TRANSACTION = 'Transaction';
    const TRANSACTION_INVOICE = 'TransactionInvoice';

    const PLUGIN_CUSTOM_PAGES = [
        'thank-you-page' => [
            self::DE_ISO3 => 'postfinancecheckout-danke-seite',
            self::EN_ISO3 => 'postfinancecheckout-thank-you-page',
            self::IT_ISO3 => 'postfinancecheckout-pagina-di-ringraziamento',
            self::FR_ISO3 => 'postfinancecheckout-page-de-remerciement',
        ],
        'payment-page' => [
            self::DE_ISO3 => 'postfinancecheckout-zahlungsseite',
            self::EN_ISO3 => 'postfinancecheckout-payment-page',
            self::IT_ISO3 => 'postfinancecheckout-pagina-di-pagamento',
            self::FR_ISO3 => 'postfinancecheckout-page-de-paiement',
        ],
        'fail-page' => [
            self::DE_ISO3 => 'postfinancecheckout-bezahlung-fehlgeschlagen',
            self::EN_ISO3 => 'postfinancecheckout-failed-payment',
            self::IT_ISO3 => 'postfinancecheckout-pagamento-fallito',
            self::FR_ISO3 => 'postfinancecheckout-paiement-echoue',
        ],
    ];


    /**
     * @param string $text
     * @param string $divider
     * @return string
     */
    public static function slugify(string $text, string $divider = '_'): string
    {
        // replace non letter or digits by divider
        $text = preg_replace('~[^\pL\d]+~u', $divider, $text);

        // transliterate
        $text = iconv('utf-8', 'us-ascii//TRANSLIT', $text);

        // remove unwanted characters
        $text = preg_replace('~[^-\w]+~', '', $text);

        // trim
        $text = trim($text, $divider);

        // remove duplicate divider
        $text = preg_replace('~-+~', $divider, $text);

        // lowercase
        $text = strtolower($text);

        return $text;
    }

    /**
     * @return string
     */
    public static function getLanguageString(): string
    {
        switch ($_SESSION['currentLanguage']->iso) {
            case self::DE_ISO3:
                return 'de_DE';

            case self::FR_ISO3:
                return 'fr_FR';

            case self::IT_ISO3:
                return 'it_IT';

            default:
                return 'en_GB';
        }
    }

    /**
     * @param $isAdmin
     * @return string
     */
    public static function getLanguageIso($isAdmin = true): string
    {
        if (!$isAdmin) {
            // The session is gone whenever the customer returns from the payment
            // provider with a fresh session. Returning null from a ": string"
            // method would be a TypeError, so always fall back to the shop language.
            return $_SESSION['cISOSprache'] ?? (Shop::getLanguageCode() ?: self::EN_ISO3);
        }

        $gettext = Shop::Container()->getGetText();
        $langTag = $_SESSION['AdminAccount']->language ?? $gettext->getLanguage();

        switch (substr((string)$langTag, 0, 2)) {
            case 'de':
                return self::DE_ISO3;

            case 'fr':
                return self::FR_ISO3;

            case 'it':
                return self::IT_ISO3;

            case 'en':
            default:
                return self::EN_ISO3;
        }
    }

    /**
     * Absolute URL of one of the plugin's own frontend link pages.
     *
     * PLUGIN_CUSTOM_PAGES only carries slugs for ger/eng/ita/fre. Any other active
     * shop language used to produce an undefined array key, turning the resulting
     * success/fail URL into the bare shop root.
     *
     * @param string $page One of the PLUGIN_CUSTOM_PAGES keys.
     * @return string
     */
    public static function getPluginPageUrl(string $page): string
    {
        $slugs = self::PLUGIN_CUSTOM_PAGES[$page] ?? [];
        if (empty($slugs)) {
            return Shop::getURL();
        }

        $iso = $_SESSION['cISOSprache'] ?? null;
        $slug = $slugs[$iso]
            ?? $slugs[Shop::getLanguageCode()]
            ?? $slugs[self::EN_ISO3]
            ?? reset($slugs);

        return Shop::getURL() . '/' . $slug;
    }

    /**
     * Renders the plugin's payment status page in place of a redirect. The shop
     * assigns cPluginTemplate from the link before it includes the page's PHP file,
     * so a page may pick its own template - which is the only way to put a message
     * where the customer cannot miss it: a session alert ends up at the top of the
     * content area, which on a long page is below the fold.
     *
     * @param \JTL\Smarty\JTLSmarty $smarty
     * @param \JTL\Plugin\PluginInterface $plugin
     * @param string $message
     * @return void
     */
    public static function assignPaymentStatusPage($smarty, $plugin, string $message): void
    {
        // The page keeps the link's heading, and that heading says "payment failed" -
        // the name of the route, not of what happened. Replacing it for this request
        // also fixes the breadcrumb, which is rendered from the same object.
        $title = self::getTranslations(
            $plugin->getLocalization(),
            ['jtl_postfinancecheckout_payment_status_title'],
            false
        )['jtl_postfinancecheckout_payment_status_title'] ?? '';
        $link = $smarty->getTemplateVars('Link');
        if ($title !== '' && $link instanceof LinkInterface) {
            $link->setTitle($title);
        }

        $smarty->assign('postfinancecheckoutPaymentStatusMessage', $message)
            ->assign('postfinancecheckoutPaymentStatusUrl', Shop::getURL())
            ->assign(
                'cPluginTemplate',
                $plugin->getPaths()->getFrontendPath() . \PFAD_PLUGIN_TEMPLATE
                . 'postfinancecheckout_payment_status.tpl'
            )
            ->assign('nFullscreenTemplate', 0);
    }

    /**
     * Where to send a customer whose order is there but whose order confirmation id
     * is not: their own order list when they are logged in, the start page for a
     * guest. The shop deletes the confirmation id as soon as the confirmation page
     * has been shown once, so it is gone on every later visit.
     *
     * @return string
     */
    public static function getCustomerOrdersUrl(): string
    {
        if ((int)($_SESSION['Kunde']->kKunde ?? 0) <= 0) {
            return Shop::getURL();
        }

        return Shop::Container()->getLinkService()->getStaticRoute('jtl.php') . '?bestellungen=1';
    }

    /**
     * @param Localization $localization
     * @param array $keys
     * @param $isAdmin
     * @return array
     */
    public static function getTranslations(Localization $localization, array $keys, $isAdmin = true): array
    {
        $translations = [];
        foreach ($keys as $key) {
            $translations[$key] = $localization->getTranslation($key, self::getLanguageIso($isAdmin));
        }

        return $translations;
    }

    /**
     * @param Localization $localization
     * @return array
     */
    public static function getPaymentStatusWithTransations(Localization $localization): array
    {
        $translations = PostFinanceCheckoutHelper::getTranslations($localization, [
            'jtl_postfinancecheckout_order_status_cancelled',
            'jtl_postfinancecheckout_order_status_open',
            'jtl_postfinancecheckout_order_status_in_processing',
            'jtl_postfinancecheckout_order_status_paid',
            'jtl_postfinancecheckout_order_status_shipped',
            'jtl_postfinancecheckout_order_status_partially_shipped',
        ]);

        return [
            '-1' => $translations['jtl_postfinancecheckout_order_status_cancelled'],
            '1' => $translations['jtl_postfinancecheckout_order_status_open'],
            '2' => $translations['jtl_postfinancecheckout_order_status_in_processing'],
            '3' => $translations['jtl_postfinancecheckout_order_status_paid'],
            '4' => $translations['jtl_postfinancecheckout_order_status_shipped'],
            '5' => $translations['jtl_postfinancecheckout_order_status_partially_shipped'],
        ];
    }

    /**
     * @param int $pluginId
     * @return ApiClient|null
     */
    public static function getApiClient(int $pluginId): ?ApiClient
    {
        if (class_exists('PostFinanceCheckout\Sdk\ApiClient')) {
            $apiClient = new PostFinanceCheckoutApiClient($pluginId);
            return $apiClient->getApiClient();
        } else {

            if (isset($_POST['Setting'])) {
                $plugin = PluginHelper::getLoaderByPluginID($pluginId)->init($pluginId);
                $translations = PostFinanceCheckoutHelper::getTranslations($plugin->getLocalization(), [
                    'jtl_postfinancecheckout_need_to_install_sdk',
                ]);
                Shop::Container()->getAlertService()->addDanger(
                    $translations['jtl_postfinancecheckout_need_to_install_sdk'],
                    'getApiClient'
                );
            }
            return null;
        }
    }

    /**
     * @param $update
     * @param $lastOrderNo
     * @return array
     *
     * This is edited JTL native function.
     */
    public static function createOrderNo($update = true, $lastOrderNo = 0): array
    {
        $conf      = Shop::getSettingSection(\CONF_KAUFABWICKLUNG);
        $number    = new Nummern(\JTL_GENNUMBER_ORDERNUMBER);
        $orderNo   = 1;
        $increment = (int)($conf['bestellabschluss_bestellnummer_anfangsnummer'] ?? 1);
        if ($number) {
            $orderNo = $number->getNummer() + $increment;
            $number->setNummer($number->getNummer() + 1);
            if ($update === true) {
                // This part is used when setting Prevent From Duplicated Order No === 'NO'. We increase order number only once (even multiple orders with same nr are completed
                // Example: setting is set to No, we accept duplicated order no. Two customers are making order with no Order 1. If both finishes the payment, next order will be Order 2, not Order 2 and Order 3
                if ($lastOrderNo === 0 || $orderNo - $lastOrderNo === 0) {
                    $number->update();
                }
            }
        }

        /*
        *   %Y = -aktuelles Jahr
        *   %m = -aktueller Monat
        *   %d = -aktueller Tag
        *   %W = -aktuelle KW
        */
        $prefix = \str_replace(
          ['%Y', '%m', '%d', '%W'],
          [\date('Y'), \date('m'), \date('d'), \date('W')],
          $conf['bestellabschluss_bestellnummer_praefix']
        );
        $suffix = \str_replace(
          ['%Y', '%m', '%d', '%W'],
          [\date('Y'), \date('m'), \date('d'), \date('W')],
          $conf['bestellabschluss_bestellnummer_suffix']
        );

        return [$prefix . $orderNo . $suffix, $orderNo];
    }

    /**
     * @param int $pluginId
     * @return string
     */
    public static function getIntegrationType(int $pluginId): string
    {
        $config = self::getConfigByID($pluginId);
        return $config[self::INTEGRATION_TYPE] ?? 'payment_page';
    }

    /**
     * Whether GDPR mode is enabled (off by default, or when setting does not exist).
     *
     * @param int $pluginId
     * @return bool
     */
    public static function isGdprModeEnabled(int $pluginId): bool
    {
        $config = self::getConfigByID($pluginId);
        return \strtolower((string)($config[self::GDPR_MODE] ?? 'no')) === 'yes';
    }

    /**
     * @param string $message
     * @return void
     */
    public static function log(string $message): void
    {
        $logFile = \PFAD_ROOT . 'templates_c/postfinancecheckout_debug.log';
        $timestamp = date('Y-m-d H:i:s');
        \file_put_contents($logFile, "[$timestamp] $message" . \PHP_EOL, \FILE_APPEND);
    }

    /**
     * @param string $tableName
     * @param string $columnName
     * @return bool
     */
    public static function checkDBColumnExists(string $tableName, string $columnName): bool
    {
        $db = Shop::Container()->getDB();
        $row = $db->getSingleObject(
            "SELECT 1 AS ok
                FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME   = :tableName
                AND COLUMN_NAME  = :columnName
            LIMIT 1",
            ['tableName' => $tableName, 'columnName' => $columnName]
        );
        return $row !== null;
    }
}

