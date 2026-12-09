# Pin major FrankenPHP + PHP line.
# Document root = /app (project root). Optional public/ is assets only — not DocumentRoot.
# Classic (default): Caddyfile + index.php
# Worker (opt-in): replace config with Caddyfile.worker + worker.php — docs/guides/frankenphp.md
FROM dunglas/frankenphp:1-php8.4-bookworm

LABEL maintainer="GEMVC Developer"

# Override APP_ENV for development
# FOR PRODUCTION: Comment out or delete the following line
ENV APP_ENV=dev
ENV SERVER_NAME=:80
# Classic mode (default) via COPY Caddyfile below.
# Worker mode — pick ONE of:
#   1) COPY Caddyfile.worker /etc/frankenphp/Caddyfile
#   2) ENV FRANKENPHP_CONFIG="worker ./worker.php" (and matching Caddyfile worker block)

WORKDIR /app

RUN install-php-extensions \
	pdo_mysql \
	pdo_pgsql \
	redis \
	apcu \
	opcache \
	@composer

COPY . .
COPY Caddyfile /etc/frankenphp/Caddyfile

RUN composer install --no-dev --optimize-autoloader \
	&& chown -R www-data:www-data /app

# Set Permissions for Development (755/644)
# FOR PRODUCTION: tighten as needed
RUN find /app -type d -exec chmod 755 {} \; \
	&& find /app -type f -exec chmod 644 {} \;
