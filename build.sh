#!/bin/bash

set -euo pipefail

ROOT_DIR="$(cd "$(dirname "$0")" && pwd)"
cd "$ROOT_DIR"

VERSION="n/a"

# Final colored status line (always printed).
print_final_status() {
    local exit_code=$?
    local ts
    ts="$(date '+%Y-%m-%d %H:%M:%S %Z')"
    if [ "$exit_code" -eq 0 ]; then
        printf '\n\033[1;32m%s\033[0m\n' "✅ STATUS: SUCCESS | VERSION: ${VERSION} | CREATED: ${ts}"
    else
        printf '\n\033[1;31m%s\033[0m\n' "❌ STATUS: FAILED | VERSION: ${VERSION} | TIME: ${ts}"
    fi
}
trap print_final_status EXIT

# 1. Повышаем версию, если передан параметр (patch, minor или major)
# Дополнительно:
# --yes  => пропустить подтверждение перед git commit
BUMP_TYPE=""
AUTO_YES=0
RELEASE_COMMENT=""
PUBLISH_RELEASE=0
while [ "$#" -gt 0 ]; do
    case "$1" in
        patch|minor|major)
            if [ -n "$BUMP_TYPE" ]; then
                echo "⚠️ Ошибка: Параметр версии указан более одного раза."
                echo "💡 Используйте: ./build.sh [patch|minor|major] [--yes] [--comment \"text\"]"
                exit 1
            fi
            BUMP_TYPE="$1"
            shift
            ;;
        --yes)
            AUTO_YES=1
            shift
            ;;
        --comment)
            if [ "$#" -lt 2 ]; then
                echo "⚠️ Ошибка: Для --comment нужно передать текст комментария."
                echo "💡 Пример: ./build.sh patch --comment \"mobile fixes\""
                exit 1
            fi
            RELEASE_COMMENT="$2"
            shift 2
            ;;
        --comment=*)
            RELEASE_COMMENT="${1#--comment=}"
            shift
            ;;
        --publish-release)
            PUBLISH_RELEASE=1
            shift
            ;;
        *)
            echo "⚠️ Ошибка: Недопустимый параметр '$1'."
            echo "💡 Используйте: ./build.sh [patch|minor|major] [--yes] [--comment \"text\"] [--publish-release] (или без параметров для пересборки текущей версии)"
            exit 1
            ;;
    esac
done

if [ -n "$BUMP_TYPE" ]; then
    echo "⬆️ Повышение версии ($BUMP_TYPE)..."
    php bin/bump-version.php "$BUMP_TYPE"
elif [ -n "${RELEASE_COMMENT// }" ]; then
    echo "ℹ️ Параметр --comment передан без bump-уровня. Комментарий будет проигнорирован."
fi

# Настройки плагина
PLUGIN_SLUG="dashd-analytics-pro"
PLUGIN_MAIN_FILE="dashd-analytics-pro.php"
BUILD_DIR="build_temp"
ARCHIVE_DIR="../dashd-archive"

# Читаем версию из заголовка WordPress плагина
VERSION=$(grep -E "^[[:space:]]*\\*[[:space:]]*Version:" "$PLUGIN_MAIN_FILE" | awk '{print $3}' | tr -d '\r')

# Проверка, что версия считалась
if [ -z "$VERSION" ]; then
    echo "❌ Ошибка: Не удалось найти версию в файле $PLUGIN_MAIN_FILE!"
    exit 1
fi

# 1.1 Автокоммит версии в git после bump (если bump был запрошен)
if [ -n "$BUMP_TYPE" ]; then
    if git rev-parse --is-inside-work-tree >/dev/null 2>&1; then
        # Commit full project snapshot for the release, not only version files.
        # This prevents drift where code changes stay local but version is pushed.
        git add -A
        if ! git diff --cached --quiet; then
            RELEASE_MSG="Release v${VERSION}"
            if [ -n "${RELEASE_COMMENT// }" ]; then
                RELEASE_MSG="${RELEASE_MSG} - ${RELEASE_COMMENT}"
            fi
            echo "📋 Файлы, которые войдут в релизный коммит:"
            git diff --cached --name-status

            if [ "$AUTO_YES" -ne 1 ]; then
                read -r -p "Подтвердить git commit \"$RELEASE_MSG\"? [y/N]: " CONFIRM_RELEASE_COMMIT
                case "$CONFIRM_RELEASE_COMMIT" in
                    y|Y|yes|YES)
                        ;;
                    *)
                        echo "⏹️ Коммит отменен пользователем. Сборка остановлена."
                        exit 1
                        ;;
                esac
            fi

            echo "📝 Git commit: $RELEASE_MSG"
            git commit -m "$RELEASE_MSG"
        else
            echo "ℹ️ Изменений версии для коммита не обнаружено."
        fi

        current_branch="$(git rev-parse --abbrev-ref HEAD)"
        echo "🚀 Git push: origin/$current_branch"
        git push -u origin "$current_branch"
    else
        echo "⚠️ Git-репозиторий не найден. Автокоммит пропущен."
    fi
fi

ZIP_NAME="${PLUGIN_SLUG}-v${VERSION}.zip"
CLI_ZIP_NAME="${PLUGIN_SLUG}-cli-v${VERSION}.zip"

echo "🚀 Сборка плагина: $PLUGIN_SLUG, Версия: $VERSION"
echo "📦 Файл архива: $ZIP_NAME"

# 2. Удаляем старые временные файлы и старый архив этой версии (если есть)
rm -rf "$BUILD_DIR"
rm -f "$ARCHIVE_DIR/$ZIP_NAME"
rm -f "$ARCHIVE_DIR/$CLI_ZIP_NAME"

# 3. Создаем временную директорию с правильным именем для WordPress
mkdir -p "$BUILD_DIR/$PLUGIN_SLUG"

# 4. Publish only runtime files; developer tooling is never copied wholesale.
echo "📂 Копирование файлов..."
for entry in "$PLUGIN_MAIN_FILE" README.md CHANGELOG.md includes assets languages; do
    if [ ! -e "$entry" ] || [ -n "$(find "$entry" -type l -print)" ]; then
        echo "Invalid runtime entry or symlink: $entry"
        exit 1
    fi
    rsync -a --exclude '.*' --exclude '*~' --exclude '*.bak' --exclude '*.orig' "$entry" "$BUILD_DIR/$PLUGIN_SLUG/"
done

for entry in bin bin/network-storage.php bin/run-plugin-update-cron.php; do
    if [ -L "$entry" ]; then echo "Invalid CLI symlink: $entry"; exit 1; fi
done
mkdir -p "$BUILD_DIR/dashd-cli/bin"
cp bin/network-storage.php bin/run-plugin-update-cron.php "$BUILD_DIR/dashd-cli/bin/"
cat > "$BUILD_DIR/dashd-cli/README.txt" <<'CLI_HELP'
Administrator tools: deploy this directory OUTSIDE the web document root.
Run with the matching installed DashD plugin active:
wp --path=/path/to/wordpress --url=https://owner.example.com eval-file /private/path/dashd-cli/bin/network-storage.php plan 2
wp --path=/path/to/wordpress --url=https://owner.example.com eval-file /private/path/dashd-cli/bin/run-plugin-update-cron.php
CLI_HELP

# Убеждаемся, что папка для готовых архивов существует
mkdir -p "$ARCHIVE_DIR"

# 5. Упаковываем в ZIP архив
echo "📦 Упаковка в архив $ZIP_NAME..."
cd "$BUILD_DIR"
zip -r "../../dashd-archive/$ZIP_NAME" "$PLUGIN_SLUG"
zip -r "../../dashd-archive/$CLI_ZIP_NAME" dashd-cli
cd "$ROOT_DIR"

# Reject development files in the installable package.
unzip -Z1 "$ARCHIVE_DIR/$ZIP_NAME" | awk -v root="$PLUGIN_SLUG/" '
    /~$|[.]bak$|[.]orig$/ { print "Backup file in runtime ZIP: " $0; bad = 1; next }
    $0 == root || $0 == root "dashd-analytics-pro.php" || $0 == root "README.md" || $0 == root "CHANGELOG.md" { next }
    index($0, root "includes/") == 1 || index($0, root "assets/") == 1 || index($0, root "languages/") == 1 { next }
    { print "Unexpected runtime ZIP entry: " $0; bad = 1 }
    END { exit bad }
'

# 6. Очищаем временную директорию
rm -rf "$BUILD_DIR"

echo "✅ Сборка успешно завершена! Готовый файл: $ARCHIVE_DIR/$ZIP_NAME"

# 7. Публикация релиза в GitHub (опционально)
if [ "$PUBLISH_RELEASE" -eq 1 ]; then
    if [ -z "$BUMP_TYPE" ]; then
        echo "⚠️ Для --publish-release требуется bump-уровень (patch|minor|major)."
        echo "💡 Пример: ./build.sh patch --publish-release"
        exit 1
    fi

    if ! git rev-parse --is-inside-work-tree >/dev/null 2>&1; then
        echo "❌ Git-репозиторий не найден. Публикация релиза невозможна."
        exit 1
    fi

    if ! command -v gh >/dev/null 2>&1; then
        echo "❌ GitHub CLI (gh) не установлен. Установите gh и повторите."
        exit 1
    fi

    if ! gh auth status >/dev/null 2>&1; then
        echo "❌ Нет авторизации в GitHub CLI. Выполните: gh auth login"
        exit 1
    fi

    TAG_NAME="v${VERSION}"
    RELEASE_TITLE="Release ${TAG_NAME}"
    RELEASE_ASSET_PATH="${ARCHIVE_DIR}/${ZIP_NAME}"

    echo "🏷️ Подготовка тега ${TAG_NAME}..."
    if git rev-parse -q --verify "refs/tags/${TAG_NAME}" >/dev/null 2>&1; then
        echo "ℹ️ Локальный тег ${TAG_NAME} уже существует."
    else
        git tag -a "${TAG_NAME}" -m "${RELEASE_TITLE}"
        echo "✅ Тег ${TAG_NAME} создан."
    fi

    if git ls-remote --tags origin "refs/tags/${TAG_NAME}" | grep -q "${TAG_NAME}$"; then
        echo "ℹ️ Тег ${TAG_NAME} уже есть на origin."
    else
        echo "🚀 Публикация тега ${TAG_NAME} в origin..."
        git push origin "${TAG_NAME}"
    fi

    if gh release view "${TAG_NAME}" >/dev/null 2>&1; then
        echo "📦 Релиз ${TAG_NAME} уже существует. Обновляю ZIP asset..."
        gh release upload "${TAG_NAME}" "${RELEASE_ASSET_PATH}" --clobber
    else
        echo "🆕 Создаю GitHub Release ${TAG_NAME}..."
        gh release create "${TAG_NAME}" "${RELEASE_ASSET_PATH}" \
            --title "${RELEASE_TITLE}" \
            --generate-notes
    fi

    RELEASE_URL="$(gh release view "${TAG_NAME}" --json url -q '.url' 2>/dev/null || true)"
    if [ -n "${RELEASE_URL}" ]; then
        echo "🔗 GitHub Release: ${RELEASE_URL}"
    fi
fi
