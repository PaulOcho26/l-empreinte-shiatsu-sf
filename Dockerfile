FROM dunglas/frankenphp:1-php8.4

WORKDIR /app

# Extensions PHP nécessaires à Symfony et PostgreSQL
RUN install-php-extensions \
    pdo_pgsql \
    curl \
    mbstring \
    intl \
    gd \
    zip \
    opcache

# Génération des cartes cadeaux imprimables
RUN apt-get update \
    && apt-get install -y --no-install-recommends python3-reportlab fonts-dejavu-core \
    && rm -rf /var/lib/apt/lists/*

# Installation de Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
