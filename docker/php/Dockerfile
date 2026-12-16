FROM php:8.4-cli

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        git \
        libicu-dev \
        libonig-dev \
        libpq-dev \
        unzip \
    && docker-php-ext-install -j"$(nproc)" intl mbstring pdo_pgsql \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
COPY docker/php/php.ini /usr/local/etc/php/conf.d/zz-enrolment-sync.ini

# The bind-mounted project is owned by a different uid than the container user.
RUN git config --system --add safe.directory /app

# Unprivileged runtime user. /app/vendor is created here so the named volume
# mounted over it inherits this ownership. The storage directory is private.
RUN useradd --create-home --uid 1000 app \
    && mkdir -p /app/vendor /var/lib/enrolment-sync \
    && chown app:app /app /app/vendor /var/lib/enrolment-sync \
    && chmod 0700 /var/lib/enrolment-sync

USER app
WORKDIR /app
