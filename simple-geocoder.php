<?php
/**
 * Plugin Name: Simple Geocoder
 * Description: A plugin to convert addresses into geographic coordinates using Nominatim API.
 * Version: 1.0
 * Author: Cau Guanabara
 */

if (!defined('ABSPATH')) {
    exit;
}

class GeoCoder {

    private $geocoding_url = 'https://nominatim.openstreetmap.org/search?q=%PLACE%&format=json&addressdetails=1&limit=1';
    private $reverse_url = 'https://nominatim.openstreetmap.org/reverse?lat=%LAT%&lon=%LON%&format=json';
    private $geojson_url = "https://nominatim.openstreetmap.org/search?";
    private $user_agent = 'Simple Geocoder - WP Plugin (contact: simple-geocoder@gmail.com)';
    public $search_max_results = 5;

    /**
     * Converte um endereço em coordenadas geográficas (latitude e longitude).
     *
     * @param string $address O endereço a ser geocodificado.
     * @return array|false Um array com 'lat' e 'lon' ou false se não for encontrado.
     */
    public function get_coords($address) {
        if (empty($address)) {
            return false;
        }

        $cache_key = md5($address);
        if ($cached_coords = $this->get_from_cache($cache_key, 'geocoding')) {
            return $cached_coords;
        }

        $url = str_replace("%PLACE%", urlencode($address), $this->geocoding_url);

        $response = wp_remote_get($url, ['user-agent' => $this->user_agent]);

        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return false;
        }

        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if (empty($data)) {
            return false;
        }
        
        $first_result = $data[0];
        $coords = [
            'lat' => $first_result['lat'],
            'lon' => $first_result['lon'],
        ];

        $this->set_to_cache($cache_key, $coords, 'geocoding');

        return $coords;
    }

    /**
     * Converte coordenadas geográficas em um endereço legível.
     *
     * @param float $lat Latitude.
     * @param float $lon Longitude.
     * @return string|false O endereço formatado ou false se não for encontrado.
     */
    public function get_address($lat, $lon) {
        if (empty($lat) || empty($lon)) {
            return false;
        }

        $cache_key = md5($lat . ',' . $lon);
        if ($cached_address = $this->get_from_cache($cache_key, 'reverse')) {
            return $cached_address;
        }

        $url = str_replace(['%LAT%', '%LON%'], [$lat, $lon], $this->reverse_url);

        $response = wp_remote_get($url, ['user-agent' => $this->user_agent]);

        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return false;
        }

        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if (empty($data) || empty($data['display_name'])) {
            return false;
        }
        
        $address = $data['display_name'];

        $this->set_to_cache($cache_key, $address, 'reverse');

        return $address;
    }

    /**
     * Busca por um local no Nominatim e retorna o GeoJSON.
     * 
     * @param string $search Termo de busca.
     * @param string $city Nome da cidade.
     * @param string $state Nome do estado.
     * @param string $country Nome do país.
     * @param string $neighborhood Nome do bairro ou região.
     * @return array O GeoJSON decodificado, ou um WP_Error.
     */
    public function geojson_search($search = '', $country = '', $state = '', $city = '', $neighborhood = '') {
        $params = ['format' => 'geojson', 'limit' => 1, 'polygon_geojson' => 1, 'addressdetails' => 1];
        if (!empty($search)) {
            $params['q'] = $search;
            $params['limit'] = $this->search_max_results;
        }
        if (!empty($city)) {
            $params['city'] = $city;
        }
        if (!empty($state)) {
            $params['state'] = $state;
        }
        if (!empty($country)) {
            if (preg_match("/^[A-Za-z]{2}$/", $country)) {
                $params['countrycodes'] = strtolower($country);
            } else {
                $params['country'] = $country;
            }
        }
        if (!empty($neighborhood)) {
            $params['neighborhood'] = $neighborhood;
        }
        $url = $this->geojson_url . http_build_query($params);

        // $cache_key = md5($url);
        // if ($cached_place = $this->get_from_cache($cache_key, 'geojson')) {
        //     return $cached_place;
        // }

        $response = wp_remote_get($url, [
            'timeout' => 10,
            'headers' => ['User-Agent' => $this->user_agent]
        ]);

        if (is_wp_error($response)) {
            return new WP_Error(
                'api_connection_error',
                'Could not connect to Nominatim API',
                ['status' => 500]
            );
        }

        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            return new WP_Error(
                'invalid_json',
                'Invalid GeoJSON response from API',
                ['response' => $body, 'status' => 500]
            );
        }

        if (empty($data['features'])) {
            return new WP_Error(
                'no_results',
                'No locations found for the given criteria',
                ['params' => $params, 'status' => 404]
            );
        }

        // $this->set_to_cache($cache_key, $data, 'geojson');

        return $data;
    }

    /**
     * Obtém dados do cache de geocodificação.
     *
     * @param string $key Chave única para o item no cache.
     * @param string $type Tipo de cache ('geocoding' ou 'reverse').
     * @return mixed Os dados do cache ou false se não forem encontrados.
     */
    private function get_from_cache($key, $type = 'request') {
        $option_key = $type . '_geocoder_cache';
        $cache_data = get_option($option_key, []);
        return isset($cache_data[$key]) ? $cache_data[$key] : false;
    }

    /**
     * Salva dados no cache de geocodificação.
     *
     * @param string $key Chave única para o item no cache.
     * @param mixed $value Os dados a serem salvos.
     * @param string $type Tipo de cache ('geocoding' ou 'reverse').
     */
    private function set_to_cache($key, $value, $type = 'request') {
        $option_key = $type . '_geocoder_cache';
        $cache_data = get_option($option_key, []);
        $cache_data[$key] = $value;
        update_option($option_key, $cache_data);
    }
}

global $geocoder;
$geocoder = new GeoCoder();