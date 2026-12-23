FROM php:8.3-cli
RUN apt-get update && apt-get install -y --no-install-recommends git unzip zip \
	&& rm -rf /var/lib/apt/lists/* \
	&& pecl install pcov xdebug \
	&& docker-php-ext-enable pcov \
	&& echo "pcov.directory=/app" > /usr/local/etc/php/conf.d/pcov-dir.ini
# Xdebug is installed but off; enable it per run for branch coverage:
#   php -d zend_extension=xdebug -d xdebug.mode=coverage -d pcov.enabled=0 vendor/bin/phpunit
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
WORKDIR /app
