<?php

/**
 * Splits PayPal's single shipping name string into a first and last name.
 *
 * @package WooCommerce\PayPalCommerce\OrderEndpoints\Helper
 */
declare (strict_types=1);
namespace WooCommerce\PayPalCommerce\OrderEndpoints\Helper;

use WooCommerce\PayPalCommerce\ApiClient\Entity\PayerName;
/**
 * Applies the same rule as splitShippingName() in the SDK v6 utils/name.js, so an
 * order gets the same names whether the front end or the server maps it. Keep
 * the two in sync.
 */
class ShippingNameSplitter
{
    /**
     * Matches the same characters as JavaScript's \s, so names split the same way as in name.js.
     */
    private const NAME_SEPARATOR = '/[\s\p{Z}\x{FEFF}]+/u';
    /**
     * Returns the payer's name parts when the shipping name is the payer's own name, otherwise splits the full name.
     *
     * @return array{0: string, 1: string}
     */
    public function split_for_payer(string $full_name, ?PayerName $payer_name): array
    {
        if ($payer_name) {
            $normalized_full_name = $this->normalize($full_name);
            $normalized_payer_full_name = $this->normalize($payer_name->given_name() . ' ' . $payer_name->surname());
            if ('' !== $normalized_full_name && $normalized_full_name === $normalized_payer_full_name) {
                return array($this->collapse_whitespace($payer_name->given_name()), $this->collapse_whitespace($payer_name->surname()));
            }
        }
        return $this->split($full_name);
    }
    /**
     * The last word is the last name, so a middle name stays with the first name.
     * Multi-word surnames such as "van der Berg" split wrongly; on orders the server
     * creates, the woocommerce_paypal_payments_shipping_name filter can correct them.
     *
     * @return array{0: string, 1: string}
     */
    public function split(string $full_name): array
    {
        $words = $this->tokenize($full_name);
        $last_name = count($words) > 1 ? (string) array_pop($words) : '';
        return array(implode(' ', $words), $last_name);
    }
    /**
     * Returns a comparison key so two names match regardless of case or spacing.
     */
    private function normalize(string $name): string
    {
        $name = $this->collapse_whitespace($name);
        return function_exists('mb_strtolower') ? mb_strtolower($name) : strtolower($name);
    }
    private function collapse_whitespace(string $name): string
    {
        return implode(' ', $this->tokenize($name));
    }
    /**
     * @return string[]
     */
    private function tokenize(string $name): array
    {
        $words = preg_split(self::NAME_SEPARATOR, $name, -1, \PREG_SPLIT_NO_EMPTY);
        // preg_split() returns false on invalid UTF-8 or a PCRE error; keep the name whole rather than drop it.
        if (\false === $words) {
            return '' === trim($name) ? array() : array(trim($name));
        }
        return $words;
    }
}
