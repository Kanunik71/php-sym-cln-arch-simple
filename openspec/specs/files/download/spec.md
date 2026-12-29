# Files Download Specification

## Purpose

Скачивание файла по подписанному URL без JWT: проверка подписи и срока действия, потоковая выдача содержимого.

## Requirements

### Requirement: Скачивание по подписанному URL без JWT
The API SHALL отдавать `GET /api/files/{id}/download` как потоковое содержимое файла без JWT, только при валидной непросроченной подписи выданного URL; заголовки — сохранённый MIME, `Content-Disposition: inline` (имя экранировано `HeaderUtils::makeDisposition`) и `X-Content-Type-Options: nosniff`.

#### Scenario: Скачивание по выданному URL
- **GIVEN** подписанный `url` из ответа API (`exp` — unix, строго больше `time()`, TTL 3600 с; `sig` — HMAC-SHA256 от `fileId|exp`)
- **WHEN** `GET /api/files/{id}/download` без JWT
- **THEN** `200`, потоковое содержимое, `Content-Disposition: inline; filename="<originalName>"` (с `filename*` для не-ASCII и санитизацией спецсимволов), `X-Content-Type-Options: nosniff`
- **Covers:** `FileControllerTest::testSignedDownloadUrlWorksWithoutJwt`

#### Scenario: Плохая подпись
- **GIVEN** download без query или с чужой/просроченной подписью (даже при JWT владельца)
- **WHEN** `GET /api/files/{id}/download`
- **THEN** `403 UNAUTHORIZED_FILE_ACCESS`, не `401`; неизвестный `id` — `404 FILE_NOT_FOUND`; отсутствующий объект в storage — `404 FILE_NOT_FOUND`; прочая ошибка чтения storage — `500`

#### Scenario: Ссылка живёт после отзыва доступа
- **GIVEN** подписанный URL выдан до изменения доступа
- **WHEN** до истечения `exp` URL используется третьим лицом
- **THEN** файл отдаётся (ссылка самодостаточна до `exp`)

### Requirement: Скачивание удалённого файла и удалённого аккаунта
The API SHALL отвечать `404 FILE_NOT_FOUND` на скачивание soft-deleted файла (отвязан/удалён как сущность) и файла, физически удалённого после retention. Файлы soft-deleted аккаунта до физической чистки по retention остаются доступны по ранее выданным подписанным URL (осознанный лаг); глобальные файлы пользователя (аватар) удаление аккаунта не затрагивает.

#### Scenario: Удалённый файл недоступен
- **GIVEN** файл soft-deleted
- **WHEN** `GET /api/files/{id}/download` по подписанному URL
- **THEN** `404 FILE_NOT_FOUND`
- **Covers:** `tests/Integration/File/FileControllerTest::testDownloadOfDeletedFileReturnsNotFound`

#### Scenario: Лаг после удаления аккаунта
- **GIVEN** аккаунт soft-deleted, его файл ещё не прошёл retention
- **WHEN** клиент скачивает файл по ранее выданному подписанному URL
- **THEN** до физической чистки файл доступен; после `app:data:cleanup-deleted` — `404 FILE_NOT_FOUND`

## Notes

- Состав файла — в [files](../spec.md); правила ролей и доступа — в требовании «Модель доступа» в [auth](../../auth/spec.md).
- Реализация: `FileDownloadQueryUseCase` ищет файл глобально по id (account scope не проверяется, чтобы сохранить лаг доступа к файлам soft-deleted аккаунта до retention); soft-deleted скрыт `FileEntityFetcher`; глобальный аватар доступен по подписанному URL из любого аккаунта. Приватность обеспечивает подпись URL, а не JWT.
- Реализация: `Content-Disposition` строится через `HeaderUtils::makeDisposition(DISPOSITION_INLINE, ...)` — имя файла санитизируется, для не-ASCII добавляется `filename*`.
- Источники: `api/src/Presentation/Controller/File/LocalFileController.php`, `api/src/Application/UseCase/File/Query/FileDownloadQueryUseCase.php`, `api/src/Infrastructure/Routing/LocalFileDownloadUrlProvider.php`, `api/src/Infrastructure/Routing/FileDownloadSignature.php`, `api/tests/Integration/File/FileControllerTest.php`.
- Контракты backend-agnostic: `FileDownloadUrlProviderInterface` только строит URL (локально — подписанный URL нашего `/download`, S3 — прямой presigned GET), `FileDownloadSignatureVerifierInterface` проверяет подпись локального URL; при S3-хранилище наш `/download`-эндпоинт в скачивании не участвует.
