# Pinned: floating php:8.2-cli-alpine moved to Alpine 3.25 / Python 3.14, where
# Semgrep's ruamel.yaml.clib no longer builds. Keep Alpine on Python 3.12 until
# Semgrep supports newer. Bump deliberately, never via a floating tag.
FROM php:8.2.36-cli-alpine3.23

RUN apk add --no-cache git unzip curl bash python3 py3-pip $PHPIZE_DEPS \
    && pip3 install --no-cache-dir --break-system-packages semgrep==1.157.0 \
    && pecl install pcov-1.0.12 \
    && docker-php-ext-enable pcov \
    && apk del $PHPIZE_DEPS \
    && apk add --no-cache make \
    && addgroup -S phptest \
    && adduser -S phptest -G phptest

COPY --from=composer:2.11.4 /usr/bin/composer /usr/bin/composer

WORKDIR /workspace
RUN chown phptest:phptest /workspace

USER phptest

ENTRYPOINT ["bash", "-c"]
CMD ["composer install --no-interaction --prefer-dist --no-scripts && make test"]
