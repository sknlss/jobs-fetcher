-- Идемпотентна: можно применять сколько угодно раз. База `jobs` создаётся отдельно (см. README).

CREATE TABLE IF NOT EXISTS feeds (
    id               serial PRIMARY KEY,
    name             text        NOT NULL,
    url              text        NOT NULL UNIQUE,      -- нормализованный адрес ленты целиком
    enabled          boolean     NOT NULL DEFAULT true,
    disabled_reason  text,
    added_at         timestamptz NOT NULL DEFAULT now(),
    last_crawled_at  timestamptz
);

CREATE TABLE IF NOT EXISTS vacancies (
    id               bigserial   PRIMARY KEY,          -- порядковый номер появления, по нему курсор «показать новые»
    hh_id            bigint      NOT NULL UNIQUE,      -- ключ вакансии на hh
    first_seen_at    timestamptz NOT NULL DEFAULT now(),
    last_seen_at     timestamptz NOT NULL DEFAULT now(),
    published_at     timestamptz,                      -- pubDate (дата ПОСЛЕДНЕЙ публикации, не создания)
    created_on       date,                             -- «Создана» из описания
    title            text        NOT NULL,
    employer         text,
    region           text,
    salary_text      text,                             -- строка про доход как пришла; 'не указан' тоже как есть
    url              text        NOT NULL,
    raw_description  text        NOT NULL              -- содержимое CDATA без изменений
);
CREATE INDEX IF NOT EXISTS vacancies_last_seen_idx ON vacancies (last_seen_at);

CREATE TABLE IF NOT EXISTS hits (
    feed_id          integer     NOT NULL REFERENCES feeds (id),
    vacancy_id       bigint      NOT NULL REFERENCES vacancies (id),
    first_seen_at    timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (feed_id, vacancy_id)
);
CREATE INDEX IF NOT EXISTS hits_vacancy_idx ON hits (vacancy_id);

CREATE TABLE IF NOT EXISTS runs (
    id               bigserial   PRIMARY KEY,
    feed_id          integer     NOT NULL REFERENCES feeds (id),
    ran_at           timestamptz NOT NULL DEFAULT clock_timestamp(),
    http_status      integer,                          -- 0 — ответа не было
    items_count      integer,                          -- NULL при ошибке
    new_hits         integer,                          -- сколько вакансий новые ИМЕННО для этой ленты
    new_vacancies    integer,                          -- сколько вообще новых в базе
    all_new          boolean     NOT NULL DEFAULT false, -- все элементы новые для ленты (детектор потерь)
    first_visit      boolean     NOT NULL DEFAULT false, -- первый успешный заход: all_new там ожидаем
    error            text
);
CREATE INDEX IF NOT EXISTS runs_feed_idx ON runs (feed_id, ran_at);

CREATE TABLE IF NOT EXISTS state (
    key              text PRIMARY KEY,
    value            text NOT NULL
);

-- v3. Только добавления. Колонки — через проверку в information_schema, чтобы на каждом подключении
-- не брать блокировку ALTER TABLE на живой базе.
DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                   WHERE table_schema = current_schema() AND table_name = 'feeds' AND column_name = 'parent_id') THEN
        ALTER TABLE feeds ADD COLUMN parent_id integer REFERENCES feeds (id);  -- лента без label=with_salary, чьё подмножество эта лента
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                   WHERE table_schema = current_schema() AND table_name = 'runs' AND column_name = 'skipped') THEN
        ALTER TABLE runs ADD COLUMN skipped boolean NOT NULL DEFAULT false;     -- заход пропущен: родитель не принёс новых
    END IF;
END
$$;

CREATE TABLE IF NOT EXISTS rules (
    id               serial PRIMARY KEY,
    label            text    NOT NULL,
    field            text    NOT NULL DEFAULT 'title' CHECK (field IN ('title', 'employer', 'description')),
    pattern          text    NOT NULL,                 -- регулярка PCRE (PHP), без разделителей, без учёта регистра
    enabled          boolean NOT NULL DEFAULT true,
    UNIQUE (label, field)
);

-- Состояние группы «работодатель + название» (v4). Нет строки = обычная; 'hidden' — скрыта; 'interesting' — интересная
-- (кнопки пока нет, структура готова). Ключи нормализованы (Listing::key). Живая v3-таблица hidden_groups переименовывается
-- один раз: её строки становятся state = 'hidden' (значение по умолчанию у новой колонки).
-- Переименование, а не пересоздание: строки не копируются и не удаляются. Число строк до и после сверяется в той же
-- транзакции; при расхождении миграция падает с ошибкой и откатывается целиком.
DO $$
DECLARE
    n_before bigint;
    n_after  bigint;
BEGIN
    IF to_regclass('hidden_groups') IS NOT NULL AND to_regclass('group_state') IS NULL THEN
        EXECUTE 'SELECT count(*) FROM hidden_groups' INTO n_before;
        ALTER TABLE hidden_groups RENAME TO group_state;
        ALTER TABLE group_state RENAME COLUMN hidden_at TO updated_at;
        ALTER TABLE group_state ADD COLUMN state text NOT NULL DEFAULT 'hidden' CHECK (state IN ('normal', 'hidden', 'interesting'));
        EXECUTE 'SELECT count(*) FROM group_state WHERE state = ''hidden''' INTO n_after;
        IF n_after <> n_before THEN
            RAISE EXCEPTION 'миграция hidden_groups -> group_state: было % строк, стало % скрытых', n_before, n_after;
        END IF;
        RAISE NOTICE 'hidden_groups -> group_state: % строк перенесено в состояние hidden', n_before;
    END IF;
END
$$;

CREATE TABLE IF NOT EXISTS group_state (
    employer_key     text        NOT NULL,
    title_key        text        NOT NULL,
    state            text        NOT NULL DEFAULT 'hidden' CHECK (state IN ('normal', 'hidden', 'interesting')),
    employer         text,
    title            text,
    updated_at       timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (employer_key, title_key)
);

DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                   WHERE table_schema = current_schema() AND table_name = 'group_state' AND column_name = 'state') THEN
        ALTER TABLE group_state ADD COLUMN state text NOT NULL DEFAULT 'hidden' CHECK (state IN ('normal', 'hidden', 'interesting'));
    END IF;
END
$$;

-- v5. Только добавления (nullable, без DEFAULT: ALTER мгновенный, живая таблица не перезаписывается).
-- desc_requested_at — единственная служебная колонка: когда нажали «подтянуть описание».
-- description — сам текст полного описания (JobPosting с страницы вакансии, как пришёл); NULL = нет. Пустую строку и заглушки не пишем.
-- raw_description — по-прежнему CDATA из ленты, не тронут. Состояние («загружается», «готово») выводится из этих двух колонок.
DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                   WHERE table_schema = current_schema() AND table_name = 'vacancies' AND column_name = 'desc_requested_at') THEN
        ALTER TABLE vacancies ADD COLUMN desc_requested_at timestamptz;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                   WHERE table_schema = current_schema() AND table_name = 'vacancies' AND column_name = 'description') THEN
        ALTER TABLE vacancies ADD COLUMN description text;
    END IF;
END
$$;
CREATE INDEX IF NOT EXISTS vacancies_desc_idx ON vacancies (hh_id) WHERE desc_requested_at IS NOT NULL OR description IS NOT NULL;
