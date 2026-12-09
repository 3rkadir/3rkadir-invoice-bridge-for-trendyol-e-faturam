<?php

namespace TYEfaturam;

defined('ABSPATH') || exit;

/**
 * Blok tabanlı ödeme sayfası: klasik ödemedekiyle aynı Bireysel / Kurumsal anahtarı (toggle),
 * Bireysel seçilince TC Kimlik No, Kurumsal seçilince Vergi No / TCKN ve Vergi Dairesi alanları.
 *
 * Arayüz assets/js/checkout-block.js ile çizilir (derleme gerektirmez); değerler WooCommerce Store API
 * "extensions" verisiyle gönderilir. Sunucu tarafında doğrulanır ve klasik ödemenin kullandığı sipariş
 * meta anahtarlarına (_billing_tef_customer_type, _billing_tax_number, _billing_tax_office) yazılır;
 * böylece fatura oluşturma, sipariş ekranı ve e-postalar klasik ve blok ödeme için aynı çalışır.
 */
class BlockCheckout
{
    private const NAMESPACE = 'ty-e-faturam';
    private const TYPE_ID   = 'ty-e-faturam/customer_type';
    private const NUMBER_ID = 'ty-e-faturam/tax_number';
    private const OFFICE_ID = 'ty-e-faturam/tax_office';

    /** Sipariş meta anahtarları (klasik ödeme ile aynı). */
    private const META_TYPE   = '_billing_tef_customer_type';
    private const META_NUMBER = '_billing_tax_number';
    private const META_OFFICE = '_billing_tax_office';

    private bool $extensionRegistered = false;

    public function register(): void
    {
        if (Settings::get('checkout_fields') !== 'yes') {
            return;
        }

        if (did_action('woocommerce_blocks_loaded')) {
            $this->registerExtension();
        } else {
            add_action('woocommerce_blocks_loaded', [$this, 'registerExtension']);
        }
        add_action('init', [$this, 'registerExtension'], 20);

        add_action('wp_enqueue_scripts', [$this, 'assets']);
        add_action('woocommerce_store_api_checkout_update_order_from_request', [$this, 'syncOrder'], 10, 2);

        // İsteğe bağlı yedek: özel arayüz yerine WooCommerce'in kendi ek alanlarını kullanmak için
        // add_filter('ty_e_faturam_block_native_fields', '__return_true');
        add_action('woocommerce_init', function (): void {
            if (apply_filters('ty_e_faturam_block_native_fields', false)) {
                $this->registerFields();
            }
        });
    }

    /** Blok ödemenin gönderdiği "extensions" verisinin şemasını kaydeder. */
    public function registerExtension(): void
    {
        if ($this->extensionRegistered || !function_exists('woocommerce_store_api_register_endpoint_data')) {
            return;
        }
        $identifier = class_exists('\\Automattic\\WooCommerce\\StoreApi\\Schemas\\V1\\CheckoutSchema')
            ? \Automattic\WooCommerce\StoreApi\Schemas\V1\CheckoutSchema::IDENTIFIER
            : 'checkout';

        try {
            woocommerce_store_api_register_endpoint_data([
                'endpoint'        => $identifier,
                'namespace'       => self::NAMESPACE,
                'data_callback'   => static fn(): array => [
                    'customer_type' => '',
                    'tax_number'    => '',
                    'tax_office'    => '',
                ],
                'schema_callback' => static fn(): array => [
                    'customer_type' => ['type' => 'string', 'context' => ['view', 'edit'], 'optional' => true],
                    'tax_number'    => ['type' => 'string', 'context' => ['view', 'edit'], 'optional' => true],
                    'tax_office'    => ['type' => 'string', 'context' => ['view', 'edit'], 'optional' => true],
                ],
                'schema_type'     => ARRAY_A,
            ]);
            $this->extensionRegistered = true;
        } catch (\Throwable $e) {
            return;
        }
    }

    public function assets(): void
    {
        if (!function_exists('is_checkout') || !is_checkout() || !function_exists('has_block') || !has_block('woocommerce/checkout')) {
            return;
        }

        wp_enqueue_style('ty-e-faturam-checkout', TY_E_FATURAM_URL . 'assets/css/checkout.css', [], TY_E_FATURAM_VERSION);
        wp_enqueue_style('ty-e-faturam-checkout-block', TY_E_FATURAM_URL . 'assets/css/checkout-block.css', ['ty-e-faturam-checkout'], TY_E_FATURAM_VERSION);

        $accent = self::color((string) Settings::get('toggle_active'), '#2271b1');
        $track = self::color((string) Settings::get('toggle_inactive'), '#e6e8eb');
        wp_add_inline_style(
            'ty-e-faturam-checkout-block',
            sprintf(
                '.tef-invoice-fields{--tef-accent:%1$s;--tef-track:%2$s;--tef-on-accent:%3$s;--tef-text:%4$s;}',
                $accent,
                $track,
                self::luminance($accent) > 0.179 ? '#111827' : '#ffffff',
                self::luminance($track) > 0.179 ? '#374151' : '#e5e7eb'
            )
        );

        wp_enqueue_script('ty-e-faturam-checkout-block', TY_E_FATURAM_URL . 'assets/js/checkout-block.js', ['wp-element', 'wp-data'], TY_E_FATURAM_VERSION, true);
        wp_localize_script('ty-e-faturam-checkout-block', 'tefBlockCheckout', [
            'defaultTckn'     => (string) Settings::get('fallback_tckn'),
            'title'           => __('Fatura Bilgileri', 'ty-e-faturam'),
            'typeLabel'       => __('Fatura Türü', 'ty-e-faturam'),
            'individualOption' => __('Bireysel', 'ty-e-faturam'),
            'corporateOption' => __('Kurumsal', 'ty-e-faturam'),
            'individualLabel' => __('TC Kimlik No', 'ty-e-faturam'),
            'corporateLabel'  => __('Vergi No / TCKN', 'ty-e-faturam'),
            'officeLabel'     => __('Vergi Dairesi', 'ty-e-faturam'),
        ]);
    }

    private static function color(string $value, string $fallback): string
    {
        $color = sanitize_hex_color($value);
        return $color ? $color : $fallback;
    }

    /** WCAG göreli parlaklık değeri (0-1); yazı rengini okunabilir seçmek için kullanılır. */
    private static function luminance(string $hex): float
    {
        $hex = ltrim($hex, '#');
        if (strlen($hex) === 3) {
            $hex = (string) preg_replace('/(.)/', '$1$1', $hex);
        }
        $channels = [];
        foreach ([0, 2, 4] as $offset) {
            $v = hexdec(substr($hex, $offset, 2)) / 255;
            $channels[] = $v <= 0.03928 ? $v / 12.92 : pow(($v + 0.055) / 1.055, 2.4);
        }
        return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
    }

    public function registerFields(): void
    {
        // Eski e-ticaret sürümlerinde bu API yoktur; sessizce atlanır, klasik ödeme etkilenmez.
        if (!function_exists('woocommerce_register_additional_checkout_field')) {
            return;
        }

        try {
            woocommerce_register_additional_checkout_field([
                'id'          => self::TYPE_ID,
                'label'       => __('Fatura Türü', 'ty-e-faturam'),
                'location'    => 'order',
                'type'        => 'select',
                'required'    => false,
                'placeholder' => __('Fatura türü seçin', 'ty-e-faturam'),
                'options'     => [
                    ['value' => 'individual', 'label' => __('Bireysel', 'ty-e-faturam')],
                    ['value' => 'corporate', 'label' => __('Kurumsal', 'ty-e-faturam')],
                ],
            ]);

            woocommerce_register_additional_checkout_field([
                'id'                => self::NUMBER_ID,
                'label'             => __('TC Kimlik No / Vergi No', 'ty-e-faturam'),
                'location'          => 'order',
                'type'              => 'text',
                'required'          => false,
                'sanitize_callback' => [$this, 'digitsOnly'],
                'attributes'        => [
                    'maxLength'    => 11,
                    'inputMode'    => 'numeric',
                    'autocomplete' => 'off',
                ],
            ]);

            woocommerce_register_additional_checkout_field([
                'id'                => self::OFFICE_ID,
                'label'             => __('Vergi Dairesi (kurumsal faturada zorunlu)', 'ty-e-faturam'),
                'location'          => 'order',
                'type'              => 'text',
                'required'          => false,
                'sanitize_callback' => 'sanitize_text_field',
            ]);
        } catch (\Throwable $e) {
            // Alan kaydı başarısız olursa ödeme sayfası bozulmasın.
            return;
        }
    }

    public function digitsOnly(mixed $value): string
    {
        return (string) preg_replace('/\D/', '', (string) $value);
    }

    /**
     * Blok ödeme siparişi oluşturulurken değerleri doğrular ve klasik meta anahtarlarına yazar.
     *
     * @param \WC_Order $order
     * @param mixed     $request \WP_REST_Request
     */
    public function syncOrder(mixed $order, mixed $request): void
    {
        if (!$order instanceof \WC_Order) {
            return;
        }

        $type   = $this->readValue($order, $request, self::TYPE_ID);
        $number = $this->digitsOnly($this->readValue($order, $request, self::NUMBER_ID));
        $office = sanitize_text_field($this->readValue($order, $request, self::OFFICE_ID));

        if (!in_array($type, ['individual', 'corporate'], true)) {
            $type = '';
        }

        $error = $this->validate($type, $number, $office);
        if ($error !== '') {
            $this->fail($error);
        }

        if ($type === 'individual') {
            $office = '';
        }

        $order->update_meta_data(self::META_TYPE, $type);
        $order->update_meta_data(self::META_NUMBER, $number);
        $order->update_meta_data(self::META_OFFICE, $office);
    }

    /**
     * Önce istekteki ek alanlardan, bulunamazsa siparişe yazılmış blok meta verisinden okur.
     *
     * @param mixed $request
     */
    private function readValue(\WC_Order $order, mixed $request, string $id): string
    {
        if (is_object($request) && method_exists($request, 'get_param')) {
            $ext = $request->get_param('extensions');
            $map = [self::TYPE_ID => 'customer_type', self::NUMBER_ID => 'tax_number', self::OFFICE_ID => 'tax_office'];
            if (is_array($ext) && isset($ext[self::NAMESPACE]) && is_array($ext[self::NAMESPACE])) {
                $key = $map[$id] ?? '';
                if ($key !== '' && isset($ext[self::NAMESPACE][$key]) && is_scalar($ext[self::NAMESPACE][$key])) {
                    return (string) $ext[self::NAMESPACE][$key];
                }
            }
            $fields = $request->get_param('additional_fields');
            if (is_array($fields) && isset($fields[$id]) && is_scalar($fields[$id])) {
                return (string) $fields[$id];
            }
        }
        return (string) $order->get_meta('_wc_other/' . $id, true);
    }

    /** Klasik ödeme ile aynı kurallar ve mesajlar. */
    private function validate(string $type, string $digits, string $office): string
    {
        $length = strlen($digits);

        if ($type === 'individual') {
            if ($digits !== '' && $length !== 11) {
                return __('Bireysel fatura için TC Kimlik No 11 haneli rakamlardan oluşmalıdır.', 'ty-e-faturam');
            }
            return '';
        }

        if ($type === 'corporate') {
            if ($digits === '') {
                return __('Kurumsal fatura için Vergi No / TCKN zorunludur.', 'ty-e-faturam');
            }
            if ($length !== 10 && $length !== 11) {
                return __('Vergi No / TCKN alanı 10 veya 11 haneli rakamlardan oluşmalıdır.', 'ty-e-faturam');
            }
            if (trim($office) === '') {
                return __('Kurumsal fatura için Vergi Dairesi zorunludur.', 'ty-e-faturam');
            }
            return '';
        }

        if ($digits !== '' && $length !== 10 && $length !== 11) {
            return __('Vergi No / TCKN alanı 10 veya 11 haneli rakamlardan oluşmalıdır.', 'ty-e-faturam');
        }
        return '';
    }

    private function fail(string $message): void
    {
        $exception = '\\Automattic\\WooCommerce\\StoreApi\\Exceptions\\RouteException';
        if (class_exists($exception)) {
            throw new $exception('tef_invalid_invoice_fields', esc_html($message), 400); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }
        throw new \Exception(esc_html($message)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
    }
}
