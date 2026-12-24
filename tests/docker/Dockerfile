ARG PHP_VERSION=8.5
FROM php:${PHP_VERSION}-cli

RUN docker-php-ext-install mysqli

COPY run.sh /usr/local/bin/run-tests

ENTRYPOINT ["run-tests"]
