ARG PHP_VERSION
FROM php:${PHP_VERSION}-cli AS auditor-laravel

WORKDIR /app

# install PHP extensions (the tests run on SQLite, built in)
#  - intl
#  - zip (Composer dist archives)
#  - xdebug (coverage, off unless XDEBUG_MODE is set)
ADD --chmod=0755 https://github.com/mlocati/docker-php-extension-installer/releases/latest/download/install-php-extensions /usr/local/bin/
RUN install-php-extensions @composer mbstring intl zip xdebug

RUN  apt-get update && apt-get install -y --no-install-recommends \
    git \
    && rm -rf /var/lib/apt/lists/*

CMD [ "php" ]
