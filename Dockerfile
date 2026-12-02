FROM php:8.3-cli

# simplexml, dom, xml, xmlreader в официальном образе уже встроены.
# pdo_pgsql — нет: ставим сами, для сборки нужен libpq-dev.
RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev \
    && docker-php-ext-install pdo_pgsql \
    && rm -rf /var/lib/apt/lists/*

# Сборка падает, если нужных расширений нет.
RUN php -r 'foreach (["SimpleXML","pdo_pgsql","openssl"] as $e) { if (!extension_loaded($e)) { fwrite(STDERR, "нет расширения $e\n"); exit(1); } }'

WORKDIR /app
COPY bin ./bin
COPY src ./src
COPY tests ./tests
COPY public ./public
COPY docker ./docker
COPY schema.sql rules.example.tsv ./

# Веб слушает 80-й порт внутри контейнера; compose публикует его на 127.0.0.1 (см. README).
ENV PHP_CLI_SERVER_WORKERS=4
CMD ["bash", "docker/entrypoint.sh"]
