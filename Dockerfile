# Image de production pour Render (et tout hôte qui lance un conteneur).
# Une seule image : Apache + PHP, sans nginx ni php-fpm séparés,
# parce que Render ne fait tourner qu'un processus par service gratuit.

# ── Étape 1 : PHP avec les extensions ──────────────────────────
FROM php:8.2-apache AS base

# libssl-dev : sans lui, l'extension mongodb se compile sans TLS
# et ne peut pas joindre un cluster Atlas (connexions chiffrées obligatoires).
# Les outils de compilation (gcc, make, autoconf) sont déjà présents
# dans la variante Debian de l'image officielle, c'est pour cela que
# pecl réussit ici alors qu'il échouait sur l'ancienne base alpine.
RUN apt-get update \
 && apt-get install -y --no-install-recommends libssl-dev pkg-config unzip \
 && docker-php-ext-install pdo_mysql \
 # Version 1.x épinglée : mongodb/mongodb 1.21 exige ext-mongodb ^1.21,
 # la branche 2.x de l'extension serait refusée par Composer.
 && pecl install mongodb-1.21.16 \
 && docker-php-ext-enable mongodb \
 && rm -rf /var/lib/apt/lists/* /tmp/pear

# ── Étape 2 : dépendances Composer ─────────────────────────────
# Composer tourne dans la même image que l'exécution : il voit donc
# ext-mongodb installée et ne refuse plus le composer.lock.
FROM base AS vendor
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --optimize-autoloader

# ── Étape 3 : tests, jamais en ligne ───────────────────────────
# Même PHP et mêmes extensions que la production, avec PHPUnit en plus. Seul
# compose.test.yaml demande cette étape (target: tests).
# EN: test stage, same PHP as production plus PHPUnit. Never deployed.
FROM vendor AS tests
RUN composer install --no-interaction --no-progress --prefer-dist
COPY app     ./app
COPY public  ./public
COPY scripts ./scripts
COPY tests   ./tests
COPY phpunit.xml ./
CMD ["vendor/bin/phpunit"]

# ── Étape 4 : image finale ─────────────────────────────────────
# Elle doit rester la dernière : Render construit la dernière étape du fichier.
# Elle part de « base », donc sans rien de l'étape des tests.
# EN: must stay last, Render builds the last stage of this file.
FROM base

# mod_rewrite : public/.htaccess renvoie toutes les URL vers index.php (Slim).
RUN a2enmod rewrite

# Ne pas annoncer les versions : « Apache/2.4.72 » et « PHP/8.2.37 » dans
# les en-têtes disent à un attaquant quelles failles connues essayer.
# expose_php retire X-Powered-By ; ServerTokens Prod réduit Server à
# « Apache » ; ServerSignature Off retire la version des pages d'erreur Apache.
# EN: do not advertise Apache and PHP versions in headers and error pages.
RUN echo "expose_php = Off" > /usr/local/etc/php/conf.d/zz-securite.ini \
 && sed -ri 's/^ServerTokens .*/ServerTokens Prod/; s/^ServerSignature .*/ServerSignature Off/' \
      /etc/apache2/conf-available/security.conf

# La racine web est public/ : app/, vendor/ et data/ restent hors d'atteinte
# du navigateur.
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
 && sed -ri 's!AllowOverride None!AllowOverride All!g' /etc/apache2/apache2.conf

# Render impose le port d'écoute via la variable PORT, au démarrage du
# conteneur : Apache lit ${PORT} dans sa configuration au lieu de 80 en dur.
# 10000 n'est qu'une valeur par défaut (celle de Render) pour un lancement local.
ENV PORT=10000
RUN sed -ri 's!^Listen 80$!Listen ${PORT}!' /etc/apache2/ports.conf \
 && sed -ri 's!<VirtualHost \*:80>!<VirtualHost *:${PORT}>!' /etc/apache2/sites-available/000-default.conf
EXPOSE 10000

WORKDIR /var/www/html
COPY --from=vendor /app/vendor ./vendor
COPY app    ./app
COPY public ./public
COPY composer.json ./
