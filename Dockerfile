# ============================================================
# Stage 1 — Node: build Vite frontend assets
# ============================================================
FROM node:20-slim AS assets

WORKDIR /app

# Copy only the files needed to run the build
COPY package.json package-lock.json* ./
RUN npm ci --no-audit --prefer-offline

# Copy source files needed by Vite
COPY vite.config.* ./
COPY resources/ ./resources/
COPY public/css/ ./public/css/
COPY public/js/  ./public/js/

RUN npm run build

# ============================================================
# Stage 2 — PHP: production application image
# ============================================================
FROM php:8.2-fpm-bookworm AS app

# --- System dependencies & PHP extensions --------------------
#
# libreoffice-core + libreoffice-writer: the headless conversion engine
# --no-install-recommends: keeps the image lean (avoids pulling in a full
#   desktop GUI stack)
#
# PHP extensions required by Laravel 12:
#   pdo_sqlite  — default DB driver (sessions, cache, queue)
#   pdo_pgsql   — optional PostgreSQL support (available on Render)
#   mbstring    — string multibyte functions
#   xml / dom   — XML parsing used by Laravel internals
#   zip         — Composer package extraction, ZipArchive in tests
#   fileinfo    — UploadedFile MIME type detection
#   bcmath      — BigDecimal math (Laravel hashing)
#   opcache     — PHP bytecode cache (production performance)
#   pcntl       — required by some Laravel queue/signal features
#
RUN apt-get update && apt-get install -y --no-install-recommends \
        # Nginx web server
        nginx \
        # LibreOffice headless (core + Writer filter for DOCX)
        libreoffice-core \
        libreoffice-writer \
        # Fonts — without these LibreOffice produces blank/garbled PDFs
        fonts-liberation \
        fonts-dejavu-core \
        # Required to compile PHP extensions below
        libpq-dev \
        libzip-dev \
        libxml2-dev \
        # GD dependencies for Image-to-PDF (JPEG + PNG support — no external PDF library needed)
        libjpeg-dev \
        libpng-dev \
        libfreetype6-dev \
        # Utilities
        unzip \
        curl \
        ca-certificates \
    && docker-php-ext-configure gd \
        --with-jpeg \
        --with-freetype \
    && docker-php-ext-install \
        pdo_pgsql \
        pdo_sqlite \
        mbstring \
        xml \
        dom \
        zip \
        fileinfo \
        bcmath \
        opcache \
        pcntl \
        gd \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

# --- Composer ------------------------------------------------
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# --- OPcache configuration -----------------------------------
RUN { \
    echo 'opcache.enable=1'; \
    echo 'opcache.memory_consumption=128'; \
    echo 'opcache.interned_strings_buffer=8'; \
    echo 'opcache.max_accelerated_files=10000'; \
    echo 'opcache.revalidate_freq=0'; \
    echo 'opcache.validate_timestamps=0'; \
    } > /usr/local/etc/php/conf.d/opcache.ini

# --- PHP upload / execution limits ---------------------------
# Single-file tools: 25 MB (Word→PDF, PDF→Word)
# Image→PDF: up to 20 images × 10 MB each; we cap per-file at 10 MB
# in the controller, but the raw multipart payload needs a generous limit.
RUN { \
    echo 'upload_max_filesize=11M'; \
    echo 'post_max_size=215M'; \
    echo 'memory_limit=512M'; \
    echo 'max_execution_time=180'; \
    echo 'max_input_time=120'; \
    } > /usr/local/etc/php/conf.d/app.ini

# --- Application source --------------------------------------
WORKDIR /var/www/html

# Copy the full project (see .dockerignore for exclusions)
COPY . .

# Inject the Vite-built assets from Stage 1
COPY --from=assets /app/public/build ./public/build

# --- Composer install (production only, no dev deps) ---------
RUN composer install \
        --no-dev \
        --no-interaction \
        --no-progress \
        --optimize-autoloader \
        --no-scripts

# --- Directory permissions -----------------------------------
# The web server user (www-data) must be able to write to:
#   storage/         — logs, compiled views, file sessions/cache
#   bootstrap/cache/ — config/route cache files
#   storage/app/temp_conversions/ — LibreOffice work dirs (created at runtime)
#
# /tmp is already world-writable; lo_profiles/ is created there at runtime.
RUN mkdir -p \
        storage/app/private \
        storage/app/public \
        storage/app/temp_conversions \
        storage/framework/cache/data \
        storage/framework/sessions \
        storage/framework/views \
        storage/logs \
        bootstrap/cache \
    && chown -R www-data:www-data \
        storage \
        bootstrap/cache \
    && chmod -R 775 \
        storage \
        bootstrap/cache

# --- Nginx configuration -------------------------------------
COPY docker/nginx.conf /etc/nginx/sites-available/default

# --- Container entrypoint ------------------------------------
COPY docker/entrypoint.sh /entrypoint.sh
RUN chmod +x /entrypoint.sh

# Render and most cloud platforms expect a single exposed port
EXPOSE 80

ENTRYPOINT ["/entrypoint.sh"]
