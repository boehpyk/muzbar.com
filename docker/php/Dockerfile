# syntax=docker/dockerfile:1

# ---------- base: shared PHP 8.4-FPM + extensions ----------
FROM php:8.4.28-fpm AS base

# Robust extension installer (handles system deps cleanly).
COPY --from=mlocati/php-extension-installer /usr/bin/install-php-extensions /usr/bin/
RUN install-php-extensions pdo_pgsql intl zip opcache gd exif

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY docker/php/php.ini /usr/local/etc/php/conf.d/zz-app.ini

# Fail the build, not the first upload (ADR-0046).
RUN php -r '$gd = function_exists("gd_info") ? gd_info() : []; exit(empty($gd["JPEG Support"]) || empty($gd["PNG Support"]) || empty($gd["WebP Support"]) || !function_exists("exif_read_data") || ini_get("upload_max_filesize") !== "10M" ? 1 : 0);'

# Mount point of the `media` volume: an empty volume takes this ownership on first mount.
RUN mkdir -p /srv/media && chown www-data:www-data /srv/media

WORKDIR /var/www/html

# ---------- development: Xdebug, permissive ini, live-mounted source ----------
FROM base AS development
RUN install-php-extensions xdebug
# `zzz-`, not `zz-`, and the extra z is load-bearing. PHP scans conf.d alphabetically and
# last-write-wins, so the dev overrides must sort AFTER the base `zz-app.ini`. They did not:
# `-` is 0x2D and `.` is 0x2E, so `zz-app-dev.ini` sorted BEFORE `zz-app.ini` and every value
# this file overrides was silently reverted by the base — most damagingly
# `opcache.validate_timestamps`, which this file sets to 1 and the base sets to 0. FPM ran with
# it Off against a live-mounted `./src`, so edited code kept serving the previous version until
# the container was restarted, and manual verification silently exercised code that was not on
# disk. `make test` is immune (CLI SAPI, fresh process per run), which is what made it dangerous:
# the automated gate stayed honest while hand-checks lied in both directions.
COPY docker/php/php.dev.ini /usr/local/etc/php/conf.d/zzz-app-dev.ini
# Source is bind-mounted in docker-compose.dev.yml; nothing is COPYied here.

# ---------- production: baked source, no dev deps, tuned opcache ----------
FROM base AS production
ENV APP_ENV=prod
COPY src/ /var/www/html/
# Pre-own the shared-volume mount point so a fresh named volume is seeded www-data-writable
# (Docker copies this dir's ownership onto an empty volume on first mount); the entrypoint
# then publishes public/ into it on every start so nginx serves assets matching this image.
#
# `sass:build` + `asset-map:compile` (ADR-0006 amendment): until public-styles the image never
# compiled assets, and with debug off AssetMapper's dev server is off too — so every /assets/ URL
# fell through to index.php and 404'd in prod while every test stayed green. The `ls` makes a
# build that produced no public or admin (Tailwind, admin-styles) stylesheet, Stimulus or live controller (listing-wizard AC-26) fail here instead of on the box.
# Every app controller under assets/controllers/ adds its own line (search-ui AC-13).
RUN composer install --no-dev --optimize-autoloader --no-interaction --no-progress \
    && php bin/console sass:build \
    && php bin/console tailwind:build --minify \
    && php bin/console asset-map:compile \
    && ls public/assets/styles/public-*.css \
          public/assets/styles/admin-*.css \
          public/assets/vendor/@hotwired/stimulus/stimulus.index-*.js \
          public/assets/@symfony/ux-live-component/live_controller-*.js \
          public/assets/controllers/search_controller-*.js \
          public/assets/vendor/leaflet/leaflet.index-*.js \
          public/assets/vendor/leaflet/dist/leaflet.min-*.css \
          public/assets/controllers/places_map_controller-*.js \
          public/assets/controllers/pin_picker_controller-*.js \
          public/assets/controllers/photo_upload_controller-*.js \
          public/assets/controllers/article_picture_controller-*.js >/dev/null \
    && mkdir -p var && chown -R www-data:www-data var \
    && mkdir -p /mnt/public && chown www-data:www-data /mnt/public
COPY docker/php/docker-entrypoint.prod.sh /usr/local/bin/docker-entrypoint
RUN chmod +x /usr/local/bin/docker-entrypoint
USER www-data
ENTRYPOINT ["docker-entrypoint"]
CMD ["php-fpm"]
# Last, so a changing SHA invalidates no earlier layer. A fixed ENV in the image, not .env: see .env.example.
ARG SENTRY_RELEASE=unknown
ENV SENTRY_RELEASE=${SENTRY_RELEASE}
