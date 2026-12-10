# Build from the repository root: docker build -f example/Dockerfile .
FROM dunglas/frankenphp:1-php8.4
RUN apt-get update && apt-get install -y --no-install-recommends unzip curl && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# A stock Laravel app, with the package from this repository and the few files below laid over it.
WORKDIR /srv
COPY composer.json /pkg/composer.json
COPY config /pkg/config
COPY database /pkg/database
COPY src /pkg/src
RUN composer create-project laravel/laravel:^12.0 app --no-dev --no-interaction --no-progress \
    && cd app \
    && composer config repositories.nuvion '{"type":"path","url":"/pkg","options":{"symlink":false}}' \
    && composer require umohpyro/nuvion-laravel:@dev --update-no-dev --no-interaction --no-progress

COPY example/bootstrap.php app/bootstrap/app.php
COPY example/web.php app/routes/web.php
COPY example/Workspace.php app/app/Workspace.php
COPY example/SecurityHeaders.php app/app/SecurityHeaders.php
COPY example/views app/resources/views
COPY example/app.css app/public/app.css
COPY example/start.sh /usr/local/bin/start
RUN chmod +x /usr/local/bin/start

WORKDIR /srv/app
ENV APP_ENV=production APP_DEBUG=false APP_NAME="Nuvion for Laravel" LOG_CHANNEL=stderr \
    SESSION_DRIVER=file SESSION_LIFETIME=480 SESSION_SECURE_COOKIE=true CACHE_STORE=file QUEUE_CONNECTION=sync
EXPOSE 80
HEALTHCHECK CMD curl -fsS http://127.0.0.1/up || exit 1
CMD ["start"]
