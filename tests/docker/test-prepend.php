<?php
/**
 * Test-image ONLY prepend. Wired via auto_prepend_file in crypto-gateway.ini,
 * which ships only in the test Docker image -- never in the add-on.
 *
 * ASTPP's login-activity logging (login.php:130) calls geoip_country_name_by_name(),
 * from the pecl geoip extension. A production ASTPP host has it; the slim
 * php:7.4-cli test image does not, so a real customer login fatals with
 * "Call to undefined function" before the session is written. This polyfill
 * lets the journey test exercise the REAL login path; it is not part of the
 * product and defining it in production would be wrong (it would mask a
 * missing geoip setup).
 */
if (!function_exists('geoip_country_name_by_name')) {
    function geoip_country_name_by_name($host) { return ''; }
}
if (!function_exists('geoip_country_code_by_name')) {
    function geoip_country_code_by_name($host) { return ''; }
}
