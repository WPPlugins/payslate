<?php

declare(strict_types=1);

namespace PaySlate\Model;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong -- WordPress bootstrap guard and legacy formatting are intentional.

final class Client
{
    public int $id;
    public string $name;
    public string $company;
    public string $email;
    public string $phone;
    public string $address_1;
    public string $address_2;
    public string $city;
    public string $state;
    public string $postal_code;
    public string $country;
    public string $tax_id;

    /** @var string[] */
    private array $client_names = [];

    /** @var string[] */
    private array $client_phones = [];

    private ?int $wp_user_id = null;

    private function __construct()
    {
    }

    public static function from_row(object $row): self
    {
        $data = get_object_vars($row);
        $client              = new self();
        $client->id          = self::integer($data, 'id');
        $client->name        = self::string($data, 'name');
        $client->company     = self::string($data, 'company');
        $client->email       = self::string($data, 'email');
        $client->phone       = self::string($data, 'phone');
        $client->address_1   = self::string($data, 'address_1');
        $client->address_2   = self::string($data, 'address_2');
        $client->city        = self::string($data, 'city');
        $client->state       = self::string($data, 'state');
        $client->postal_code = self::string($data, 'postal_code');
        $client->country     = self::string($data, 'country');
        $client->tax_id      = self::string($data, 'tax_id');
        $client->client_names  = self::decode_list($data['names'] ?? null);
        $client->client_phones = self::decode_list($data['phones'] ?? null);
        $client->wp_user_id    = isset($data['wp_user_id']) ? self::integer($data, 'wp_user_id') : null;

        return $client;
    }

    public function display_name(): string
    {
        return !empty($this->company) ? $this->company : $this->name;
    }

    /**
     * @return string[]
     */
    public function names(): array
    {
        return $this->client_names;
    }

    /**
     * @return string[]
     */
    public function phones(): array
    {
        return $this->client_phones !== [] ? $this->client_phones : ($this->phone !== '' ? [$this->phone] : []);
    }

    public function wp_user_id(): ?int
    {
        return $this->wp_user_id;
    }

    public function country_name(): string
    {
        if (empty($this->country)) {
            return '';
        }

        $countries = self::countries();

        if (function_exists('WC') && method_exists(WC()->countries, 'get_countries')) {
            $countries = WC()->countries->get_countries();
        }

        $name = $countries[$this->country] ?? $this->country;
        return preg_replace('/\s*\([A-Z]{2,3}\)\s*$/', '', $name);
    }

    /**
     * @return array<string, string>
     */
    public static function countries(): array
    {
        return [
            'US' => 'United States', 'CA' => 'Canada', 'GB' => 'United Kingdom', 'AU' => 'Australia',
            'DE' => 'Germany', 'FR' => 'France', 'ES' => 'Spain', 'IT' => 'Italy', 'NL' => 'Netherlands',
            'BE' => 'Belgium', 'AT' => 'Austria', 'CH' => 'Switzerland', 'SE' => 'Sweden', 'NO' => 'Norway',
            'DK' => 'Denmark', 'FI' => 'Finland', 'IE' => 'Ireland', 'PT' => 'Portugal', 'PL' => 'Poland',
            'CZ' => 'Czech Republic', 'RO' => 'Romania', 'HU' => 'Hungary', 'GR' => 'Greece', 'HR' => 'Croatia',
            'BG' => 'Bulgaria', 'SK' => 'Slovakia', 'SI' => 'Slovenia', 'LT' => 'Lithuania', 'LV' => 'Latvia',
            'EE' => 'Estonia', 'LU' => 'Luxembourg', 'MT' => 'Malta', 'CY' => 'Cyprus',
            'JP' => 'Japan', 'CN' => 'China', 'IN' => 'India', 'KR' => 'South Korea', 'SG' => 'Singapore',
            'HK' => 'Hong Kong', 'TW' => 'Taiwan', 'MY' => 'Malaysia', 'TH' => 'Thailand', 'PH' => 'Philippines',
            'ID' => 'Indonesia', 'VN' => 'Vietnam', 'NZ' => 'New Zealand',
            'BR' => 'Brazil', 'MX' => 'Mexico', 'AR' => 'Argentina', 'CO' => 'Colombia', 'CL' => 'Chile',
            'PE' => 'Peru', 'EC' => 'Ecuador', 'VE' => 'Venezuela', 'UY' => 'Uruguay', 'PY' => 'Paraguay',
            'BO' => 'Bolivia', 'CR' => 'Costa Rica', 'PA' => 'Panama', 'GT' => 'Guatemala', 'HN' => 'Honduras',
            'SV' => 'El Salvador', 'NI' => 'Nicaragua', 'DO' => 'Dominican Republic', 'PR' => 'Puerto Rico',
            'CU' => 'Cuba', 'JM' => 'Jamaica', 'TT' => 'Trinidad and Tobago',
            'ZA' => 'South Africa', 'NG' => 'Nigeria', 'KE' => 'Kenya', 'EG' => 'Egypt', 'MA' => 'Morocco',
            'GH' => 'Ghana', 'TZ' => 'Tanzania', 'ET' => 'Ethiopia',
            'IL' => 'Israel', 'AE' => 'United Arab Emirates', 'SA' => 'Saudi Arabia', 'QA' => 'Qatar',
            'KW' => 'Kuwait', 'BH' => 'Bahrain', 'OM' => 'Oman', 'JO' => 'Jordan', 'LB' => 'Lebanon',
            'TR' => 'Turkey', 'UA' => 'Ukraine', 'RU' => 'Russia', 'IS' => 'Iceland',
        ];
    }

    public function full_address(): string
    {
        $city_state = implode(', ', array_filter([$this->city, $this->state]));
        $city_line  = trim($city_state . ' ' . $this->postal_code);

        $parts = array_filter([
            $this->address_1,
            $this->address_2,
            $city_line,
            $this->country_name(),
        ]);

        return implode("\n", $parts);
    }

    /**
     * @param mixed $json
     * @return string[]
     */
    private static function decode_list($json): array
    {
        if (!is_string($json) || $json === '') {
            return [];
        }

        $values = json_decode($json, true);
        if (!is_array($values)) {
            return [];
        }

        return array_values(array_filter($values, 'is_string'));
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function string(array $data, string $key): string
    {
        $value = $data[$key] ?? '';
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function integer(array $data, string $key): int
    {
        $value = $data[$key] ?? 0;
        return is_scalar($value) ? (int) $value : 0;
    }
}
