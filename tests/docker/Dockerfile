# Crypto Gateway -- dev/test image.
#
# PHP 7.4, chosen over the 7.0 named in doc/Installation/debian8_installation.rst:25
# because php:7.0-cli sits on Debian jessie, whose apt repositories are archived,
# so no extension needing a dev package can be installed there any more. 7.4 is
# the last 7.x release and nothing in this codebase depends on 7.0/7.1 behaviour:
#
#   - mcrypt (removed in PHP 7.2) is only touched by CodeIgniter's Encrypt
#     library, which falls back to XOR when the function is absent
#     (system/libraries/Encrypt.php:49).
#   - No curly-brace string offsets in system/ (removed in PHP 8).
#
# PHP 8 is deliberately NOT used. ASTPP V6 predates it, and the comparison
# semantics it changed are load-bearing here -- accounts_model.php:518 compares
# a string payment type against an integer, which silently flips behaviour
# between 7.x and 8.x.
FROM php:7.4-cli

RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        default-mysql-client \
        libgettextpo-dev \
        locales \
    ; \
    sed -i 's/^# de_DE.UTF-8/de_DE.UTF-8/; s/^# en_US.UTF-8/en_US.UTF-8/' /etc/locale.gen; \
    locale-gen; \
    rm -rf /var/lib/apt/lists/*; \
    docker-php-ext-install -j"$(nproc)" mysqli gettext bcmath

# de_DE.UTF-8 is generated because the money path has to be PROVEN indifferent
# to it, and an absent locale would make that proof vacuous: setlocale() returns
# FALSE for a locale that does not exist, the process stays in "C", and a test
# asserting "the amounts are the same under de_DE" would pass without de_DE ever
# having been active.
#
# The hazard is real and in-tree. application/libraries/locale.php:46 calls
# setlocale(LC_ALL, ...), and LC_ALL includes LC_NUMERIC -- under PHP 7.x that
# makes casting a float to string emit a decimal COMMA. ASTPP's bundled TCPDF
# already defends itself with setlocale(LC_NUMERIC, 'C'), so someone has hit
# this before. Our answer is different: the money path never converts a float to
# a string at all, it uses bcmath on decimal strings throughout.

# gettext() is called throughout the application and there is no polyfill, so
# ext-gettext is mandatory rather than optional.

# application/config/config.php:20 calls this unconditionally at bootstrap:
#     $astpp_config = parse_ini_file("/var/lib/astpp/astpp-config.conf");
# Without it the application cannot start at all. database.php then reads the
# database credentials out of the same array, which is why no core config file
# needs to be overridden for this environment.
RUN mkdir -p /var/lib/astpp
COPY astpp-config.conf /var/lib/astpp/astpp-config.conf

# See the file itself for why output_buffering is mandatory rather than tuning.
COPY crypto-gateway.ini /usr/local/etc/php/conf.d/crypto-gateway.ini
COPY test-prepend.php /usr/local/etc/php/test-prepend.php

WORKDIR /var/www/html/astpp

CMD ["sleep", "infinity"]
