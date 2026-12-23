#!/usr/bin/env bash
set -euo pipefail

# Installs a tagged release in place.
#
#   bash Update.sh            asks which tag to install
#   bash Update.sh -v <tag>   installs without asking; /admin/update runs this
#
# A failed update leaves the server on the release it was running:
#
# - Before any file changes, the release is checked against this server (PHP
#   version and extensions, and composer's own check of the lock file). If the
#   check fails the script stops and nothing is changed.
# - vendor/, public/build/, public/bundles/ and .env.local.php are copied to
#   var/update-rollback/ first. If a step after the checkout fails, the script
#   checks out the previous commit again, puts those copies back and clears the
#   prod cache. That needs neither the network nor composer or npm.
# - Database migrations that already ran are not reverted, and uploads moved out
#   of public/ are not moved back. The output says when either happened.
#
# Exit status: 0 done, 1 refused before starting, 3 stopped with nothing
# changed, 4 failed and rolled back, 5 failed and the rollback is incomplete.
readonly EXIT_UNCHANGED=3
readonly EXIT_ROLLED_BACK=4
readonly EXIT_ROLLBACK_FAILED=5

VER=""
while getopts ":v:" opt; do
	case "$opt" in
		v) VER="$OPTARG" ;;
		\?) echo "Invalid option -$OPTARG" >&2
			exit 1
			;;
		:) echo "Option -$OPTARG requires an argument." >&2
			exit 1
			;;
	esac
done

cd "$(dirname "$(readlink -f "$0")")"

export APP_ENV=prod
export APP_DEBUG=0

# 1 when started with -v: progress and the result are then printed as lines
# that /admin/update parses.
UNATTENDED=0

# check: nothing is changed yet. install: files are being replaced.
# rollback: the previous release is being restored. done: installed.
PHASE=check
CURRENT_STEP=""
CURRENT_STEP_TITLE=""
LAST_PERCENT=0
OUTPUT_DETACHED=0

TARGET=""
TARGET_SHA=""
PREV_SHA=""
PREV_BRANCH=""
PREV_NAME=""
SKIP_CHECKOUT=0
CHECKED_OUT=0
MIGRATE_STARTED=0
UPLOADS_BEFORE=0
PREFLIGHT_SUMMARY=""

readonly ROLLBACK_DIR="var/update-rollback"
# Tracked local changes that this run discards, kept as a patch.
LOCAL_PATCH=""
readonly UPDATE_LOG="var/log/update.log"
# What an install replaces outside git and the database.
readonly SNAPSHOT_PATHS=(vendor public/build public/bundles .env.local.php)

prompt() {
	local reply
	read -r -p "$1" reply </dev/tty
	printf '%s' "$reply"
}

is_prerelease() {
	[[ "$1" == *-* && "$1" != *-stable ]]
}

current_version() {
	git describe --tags --exact-match HEAD 2>/dev/null \
		|| git describe --tags --always HEAD 2>/dev/null \
		|| printf 'unknown'
}

prepend_path() {
	[[ -d "$1" ]] || return 0
	case ":${PATH}:" in
		*":$1:"*) ;;
		*) PATH="$1:${PATH}" ;;
	esac
}

add_nvm_node_bin() {
	local nvm_nodes="${1}/.nvm/versions/node"
	[[ -d "$nvm_nodes" ]] || return 0
	local latest
	latest="$(find "$nvm_nodes" -mindepth 1 -maxdepth 1 -type d -name 'v*' | sort -V | tail -1)"
	[[ -n "$latest" && -x "${latest}/bin/node" ]] && prepend_path "${latest}/bin"
}

# sudo -u www-data -H replaces PATH. Node is often only in the operator's nvm.
setup_path() {
	prepend_path /usr/local/bin
	prepend_path /usr/bin
	add_nvm_node_bin "${HOME:-}"
	if [[ -n "${SUDO_USER:-}" ]]; then
		local sudo_home
		sudo_home="$(getent passwd "$SUDO_USER" | cut -d: -f6)"
		add_nvm_node_bin "$sudo_home"
		prepend_path "${sudo_home}/.local/bin"
		prepend_path "${sudo_home}/.volta/bin"
	fi
	export PATH
}

# Print one line to stdout (1) or stderr (2). When whoever reads the output is
# gone the write fails; the output then moves to a file, see detach_output.
emit() {
	printf '%s\n' "$2" >&"$1" 2>/dev/null && return 0
	[[ "$OUTPUT_DETACHED" -eq 0 ]] || return 0
	detach_output
	printf '%s\n' "$2" >&"$1" 2>/dev/null || true
}

log() {
	emit 1 "$*"
}

warn() {
	emit 2 "$*"
}

progress() {
	local percent="$1"
	local step="$2"
	shift 2
	LAST_PERCENT="$percent"
	if [[ "$UNATTENDED" -eq 1 ]]; then
		log "__BK_PROGRESS__|${percent}|${step}|$*"
	else
		log ""
		log "$*"
	fi
}

begin_step() {
	CURRENT_STEP="$1"
	CURRENT_STEP_TITLE="$3"
	progress "$2" "$1" "$3"
}

# How the run ended, for /admin/update: outcome, the step it ended in, flags
# (comma separated: migrations, uploads) and one line of detail.
result() {
	[[ "$UNATTENDED" -eq 1 ]] || return 0
	log "__BK_RESULT__|$1|$2|$3|$4"
}

# Stop while nothing has been changed yet.
stop_unchanged() {
	warn "$*"
	warn "Nothing was changed. Still running $(current_version)."
	result unchanged "$CURRENT_STEP" "" "$*"
	exit "$EXIT_UNCHANGED"
}

need_cmd() {
	if ! command -v "$1" >/dev/null 2>&1; then
		warn "Missing command: $1 (not in PATH for $(whoami))"
		warn "sudo resets PATH. Either install Node.js system-wide, or pass your PATH:"
		warn "  sudo -u www-data -H env PATH=\"\$PATH\" bash ./Update.sh"
		warn "Check as your own user: command -v node; command -v npm"
		warn "Nothing was changed. Still running $(current_version)."
		result unchanged "$CURRENT_STEP" "" "Missing command: $1 (not in PATH for $(whoami))"
		exit "$EXIT_UNCHANGED"
	fi
}

need_cmds() {
	need_cmd git
	need_cmd php
	need_cmd composer
	need_cmd npm
	need_cmd node
	log "Using php $(command -v php) ($(php -r 'echo PHP_VERSION;' 2>/dev/null || echo unknown)), node $(command -v node) ($(node -v)), npm $(command -v npm)"
}

version_ok() {
	[[ "$1" =~ ^v?[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.]+)?$ ]]
}

# Move legacy public uploads into the private uploads/ tree (idempotent).
# Must run on both interactive and unattended upgrades; /admin/update uses -v.
migrate_public_uploads() {
	for dir in signatures incoming-invoices; do
		if [ -d "public/uploads/$dir" ]; then
			mkdir -p "uploads/$dir"
			find "public/uploads/$dir" -maxdepth 1 -type f -exec mv -n {} "uploads/$dir/" \;
			rmdir "public/uploads/$dir" 2>/dev/null || true
		fi
	done
	rmdir public/uploads 2>/dev/null || true
}

count_public_uploads() {
	local dir count=0 found
	for dir in signatures incoming-invoices; do
		if [[ -d "public/uploads/$dir" ]]; then
			found="$(find "public/uploads/$dir" -maxdepth 1 -type f | wc -l)"
			count=$((count + found))
		fi
	done
	printf '%s' "$count"
}

# Migrations the target release adds to the one that is installed.
new_migrations() {
	git diff --name-only --diff-filter=A "$PREV_SHA" "$TARGET_SHA" -- migrations/ 2>/dev/null \
		| sed -n 's#^migrations/\(.*\)\.php$#\1#p' \
		| paste -sd ' ' -
}

# Can this server install and run the release? Reads the release's own
# composer.json and composer.lock from git, so no file is changed.
preflight() {
	local tmp output status

	tmp="$(mktemp -d)" || {
		PREFLIGHT_SUMMARY="Could not create a temporary directory for the release check."
		return 1
	}

	if ! git show "${TARGET}:composer.json" >"${tmp}/composer.json" 2>/dev/null \
		|| ! git show "${TARGET}:composer.lock" >"${tmp}/composer.lock" 2>/dev/null; then
		rm -rf "$tmp"
		PREFLIGHT_SUMMARY="Release ${TARGET} has no composer.json or composer.lock to check."
		return 1
	fi

	# The PHP that is really installed. Composer below resolves as the PHP
	# version pinned in config.platform.php, so it cannot tell.
	status=0
	output="$(php bin/update-preflight.php "${tmp}/composer.json" "${tmp}/composer.lock" 2>&1)" || status=$?
	[[ -z "$output" ]] || log "$output"
	if [[ "$status" -ne 0 ]]; then
		rm -rf "$tmp"
		PREFLIGHT_SUMMARY="$(printf '%s\n' "$output" | sed -n 's/^Error: //p' | paste -sd ' ' -)"
		PREFLIGHT_SUMMARY="${PREFLIGHT_SUMMARY:-The release check could not run (exit status ${status}).}"
		PREFLIGHT_SUMMARY="This server cannot run ${TARGET}. ${PREFLIGHT_SUMMARY}"
		return 1
	fi

	# Composer's own verdict on the lock file: the check that refuses
	# "composer install" after the checkout, asked before it.
	status=0
	output="$(composer install --dry-run --no-dev --no-interaction --no-scripts --no-plugins --working-dir="$tmp" 2>&1)" || status=$?
	rm -rf "$tmp"
	if [[ "$status" -ne 0 ]]; then
		log "$output"
		PREFLIGHT_SUMMARY="Composer cannot install the packages of ${TARGET} on this server (see the log)."
		return 1
	fi

	log "This server meets the requirements of ${TARGET}."
}

# Copy what the install replaces, so a rollback can put it back as it was.
take_snapshot() {
	local path

	rm -rf "$ROLLBACK_DIR" || return 1
	mkdir -p "$ROLLBACK_DIR" || return 1
	for path in "${SNAPSHOT_PATHS[@]}"; do
		if [[ -e "$path" ]]; then
			mkdir -p "${ROLLBACK_DIR}/$(dirname "$path")" || return 1
			cp -a "$path" "${ROLLBACK_DIR}/${path}" || return 1
		fi
	done

	if [[ "$SKIP_CHECKOUT" -eq 0 ]] && ! git diff --quiet HEAD --; then
		LOCAL_PATCH="var/update-discarded-changes-$(date '+%Y%m%d-%H%M%S').patch"
		git diff --binary HEAD -- >"$LOCAL_PATCH" || return 1
		log "The tracked local changes that the update discards are saved in ${LOCAL_PATCH}."
	fi

	UPLOADS_BEFORE="$(count_public_uploads)"
	: >"${ROLLBACK_DIR}/.complete" || return 1
}

restore_snapshot() {
	local path failed=0

	# Never delete vendor/ and the rest without a full copy to put back.
	[[ -f "${ROLLBACK_DIR}/.complete" ]] || return 1
	for path in "${SNAPSHOT_PATHS[@]}"; do
		rm -rf "$path" || failed=1
		if [[ -e "${ROLLBACK_DIR}/${path}" ]]; then
			mv "${ROLLBACK_DIR}/${path}" "$path" || failed=1
		fi
	done

	return "$failed"
}

# The steps that replace the installed release. Every command is checked by
# hand: the caller tests the result, and bash ignores "set -e" inside a function
# whose result is tested.
install_release() {
	if [[ "$SKIP_CHECKOUT" -eq 0 ]]; then
		begin_step checkout 40 "Checking out ${TARGET}."
		CHECKED_OUT=1
		git checkout --detach --force "$TARGET" || return 1
	fi

	begin_step composer 60 "Installing PHP dependencies."
	composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist || return 1
	composer dump-env prod || return 1

	begin_step frontend 80 "Building the frontend."
	# Encore and webpack live in devDependencies; do not use --omit=dev.
	npm ci || return 1
	npm run build || return 1

	begin_step uploads 88 "Moving uploaded documents out of the public web directory."
	migrate_public_uploads || return 1

	begin_step migrate 90 "Running database migrations."
	MIGRATE_STARTED=1
	php bin/console doctrine:migrations:migrate --no-interaction --env=prod || return 1

	begin_step cache 97 "Clearing application cache."
	php bin/console cache:clear --env=prod || return 1
}

# Return to the release that was installed before, then exit. Called when a
# step of install_release failed or the run was interrupted.
roll_back() {
	local reason="$1"
	local failed_step="$CURRENT_STEP"
	local problems=() flags=() notes=() migrations="" uploads_now problem

	# From here every failure is recorded and reported, never fatal.
	set +e
	PHASE=rollback
	warn "${reason} Step: ${failed_step} (${CURRENT_STEP_TITLE})"
	progress "$LAST_PERCENT" rollback "Update failed at step \"${failed_step}\". Returning to ${PREV_NAME}."

	if [[ "$CHECKED_OUT" -eq 1 ]]; then
		log "Rollback: checking out ${PREV_NAME}."
		if [[ -n "$PREV_BRANCH" ]]; then
			git checkout --force "$PREV_BRANCH" || problems+=("git could not check out ${PREV_BRANCH} again.")
		else
			git checkout --detach --force "$PREV_SHA" || problems+=("git could not check out ${PREV_SHA} again.")
		fi

		if [[ -n "$LOCAL_PATCH" && -s "$LOCAL_PATCH" && "${#problems[@]}" -eq 0 ]]; then
			if git apply --whitespace=nowarn "$LOCAL_PATCH"; then
				rm -f "$LOCAL_PATCH"
				log "Rollback: the tracked local changes are back in place."
			else
				problems+=("The tracked local changes could not be applied again; they are kept in ${LOCAL_PATCH}.")
			fi
		fi
	fi

	log "Rollback: putting back vendor/, public/build/, public/bundles/ and .env.local.php."
	restore_snapshot || problems+=("The copies in ${ROLLBACK_DIR}/ could not all be put back.")

	log "Rollback: clearing the prod cache."
	if ! php bin/console cache:clear --env=prod; then
		# The cache is still the failed release's. Without it the next request
		# builds a fresh one, if the restored release can boot at all.
		rm -rf var/cache/prod || true
		problems+=("cache:clear failed for ${PREV_NAME}, so it is not confirmed that it runs. var/cache/prod was removed.")
	fi

	if [[ "$MIGRATE_STARTED" -eq 1 ]]; then
		migrations="$(new_migrations)"
		if [[ -n "$migrations" ]]; then
			flags+=(migrations)
			notes+=("Database migrations of ${TARGET} may have run and were NOT reverted: ${migrations}. The database may no longer match ${PREV_NAME}: fix the cause and update again, or restore a database backup.")
		fi
	fi

	uploads_now="$(count_public_uploads)"
	if [[ "$uploads_now" -lt "$UPLOADS_BEFORE" ]]; then
		flags+=(uploads)
		if git cat-file -e "${PREV_SHA}:src/Command/MigratePublicUploadsCommand.php" 2>/dev/null; then
			notes+=("$((UPLOADS_BEFORE - uploads_now)) uploaded file(s) were moved from public/uploads/ to uploads/ and stay there; ${PREV_NAME} reads them from uploads/ too.")
		else
			notes+=("$((UPLOADS_BEFORE - uploads_now)) uploaded file(s) were moved from public/uploads/ to uploads/ and were NOT moved back; ${PREV_NAME} expects them in public/uploads/.")
		fi
	fi

	for problem in ${notes[@]+"${notes[@]}"}; do
		warn "$problem"
	done

	if [[ "${#problems[@]}" -eq 0 ]]; then
		rm -rf "$ROLLBACK_DIR" || true
		warn "The update to ${TARGET} failed at step \"${failed_step}\" and was rolled back. Running $(current_version) again."
		result rolled_back "$failed_step" "$(IFS=,; printf '%s' "${flags[*]-}")" "${notes[*]-}"
		exit "$EXIT_ROLLED_BACK"
	fi

	warn "The update to ${TARGET} failed at step \"${failed_step}\" and the ROLLBACK IS INCOMPLETE:"
	for problem in "${problems[@]}"; do
		warn "  - ${problem}"
	done
	warn "The installation may not work until it is repaired. Copies of the previous vendor/, public/build/, public/bundles/ and .env.local.php that were not put back are in ${ROLLBACK_DIR}/."
	warn "To install a release again, run as the web user: bash Update.sh"
	result rollback_failed "$failed_step" "$(IFS=,; printf '%s' "${flags[*]-}")" "${problems[*]} ${notes[*]-}"
	exit "$EXIT_ROLLBACK_FAILED"
}

# The terminal or the web request that started the update is gone. Writing to
# it fails, or kills the script and every command it starts, so write to a
# file. PHP starts the script with SIGPIPE ignored: bash cannot trap it then,
# and emit comes here when a write fails.
detach_output() {
	[[ "$OUTPUT_DETACHED" -eq 0 ]] || return 0
	OUTPUT_DETACHED=1
	mkdir -p "$(dirname "$UPDATE_LOG")" 2>/dev/null || true
	exec >>"$UPDATE_LOG" 2>&1 || exec >/dev/null 2>&1
	log "--- $(date '+%Y-%m-%d %H:%M:%S') The terminal or web request that started the update went away; output continues here."
}

on_signal() {
	case "$1" in
		PIPE|HUP)
			# Carry on. A command that was killed by the same signal fails its
			# step, and that rolls the update back.
			detach_output
			return 0
			;;
	esac

	case "$PHASE" in
		install)
			roll_back "Interrupted (SIG$1)."
			;;
		rollback)
			warn "The rollback is running and is not interrupted."
			;;
		done)
			exit 130
			;;
		*)
			warn "Interrupted. Nothing was changed."
			exit 130
			;;
	esac
}

trap 'on_signal INT' INT
trap 'on_signal TERM' TERM
trap 'on_signal HUP' HUP
trap 'on_signal PIPE' PIPE

# Check, install, and on failure roll back. Returns only when the release is
# installed.
perform_update() {
	TARGET="$1"
	TARGET_SHA="$(git rev-parse "refs/tags/${TARGET}^{commit}")"
	PREV_SHA="$(git rev-parse HEAD)"
	PREV_BRANCH="$(git symbolic-ref -q --short HEAD || true)"
	PREV_NAME="$(current_version)"

	begin_step preflight 32 "Checking that this server can run ${TARGET}."
	preflight || stop_unchanged "$PREFLIGHT_SUMMARY"

	log "Saving the installed release in ${ROLLBACK_DIR}/ for a rollback."
	take_snapshot || stop_unchanged "Could not copy the installed release to ${ROLLBACK_DIR}/ for a rollback. Check free disk space and the permissions of var/."

	PHASE=install
	if ! install_release; then
		roll_back "A step of the update failed."
	fi
	PHASE=done

	rm -rf "$ROLLBACK_DIR" || true
}

run_unattended() {
	UNATTENDED=1

	if [[ -z "$VER" ]] || ! version_ok "$VER"; then
		echo "Invalid version." >&2
		exit 1
	fi

	if [[ "$(id -u)" -eq 0 ]]; then
		echo "Do not run as root. Use the web user, for example: sudo -u www-data -H bash $0 -v $VER" >&2
		exit 1
	fi

	setup_path
	begin_step requirements 10 "Checking update requirements."
	need_cmds

	begin_step fetch 25 "Fetching tags from origin."
	git fetch origin --tags --prune || stop_unchanged "Could not fetch the tags from origin."

	if ! git rev-parse -q --verify "refs/tags/${VER}" >/dev/null; then
		stop_unchanged "Unknown tag: ${VER}"
	fi

	if is_prerelease "$VER"; then
		log "Warning: ${VER} is a pre-release."
	fi

	if [[ -n "$(git status --porcelain)" ]]; then
		log "Working tree has local changes. Tracked changes will be discarded. Untracked files such as .env.local are kept."
	fi

	perform_update "$VER"

	progress 100 done "Update completed."
	log "Done. Running $(current_version)."
}

run_interactive() {
	local tags=() releases=() prereleases=()
	local tag current head_sha default choice confirm_pre rebuild confirm

	echo "Birokrat update"
	echo "---------------"
	if [[ "$(id -u)" -eq 0 ]]; then
		echo "Do not run as root. Use the web user, for example: sudo -u www-data -H bash $0" >&2
		exit 1
	fi

	setup_path
	need_cmds

	echo
	echo "Fetching tags from origin (working tree is not changed yet)..."
	git fetch origin --tags --prune || stop_unchanged "Could not fetch the tags from origin."

	mapfile -t tags < <(git tag -l --sort=-v:refname)
	if [[ ${#tags[@]} -eq 0 ]]; then
		echo "No tags found on origin. Tag a release on master before updating this server." >&2
		exit 1
	fi

	current="$(current_version)"
	head_sha="$(git rev-parse --short HEAD)"
	echo
	echo "Current checkout: ${current}  (${head_sha})"
	if [[ -n "$(git status --porcelain)" ]]; then
		echo "Working tree has local changes. A confirmed update will discard them (untracked files such as .env.local are kept)."
	fi

	for tag in "${tags[@]}"; do
		if is_prerelease "$tag"; then
			prereleases+=("$tag")
		else
			releases+=("$tag")
		fi
	done

	echo
	if [[ ${#releases[@]} -gt 0 ]]; then
		echo "Releases (production):"
		for tag in "${releases[@]}"; do
			if [[ "$tag" == "$current" ]]; then
				echo "  ${tag}  (current)"
			else
				echo "  ${tag}"
			fi
		done
	else
		echo "No production release tags (X.Y.Z) found."
	fi

	if [[ ${#prereleases[@]} -gt 0 ]]; then
		echo
		echo "Pre-releases (not for production unless you intend to test):"
		for tag in "${prereleases[@]}"; do
			if [[ "$tag" == "$current" ]]; then
				echo "  ${tag}  (current)"
			else
				echo "  ${tag}"
			fi
		done
	fi

	default=""
	if [[ ${#releases[@]} -gt 0 ]]; then
		default="${releases[0]}"
	fi

	echo
	echo "This server should normally track a release tag, not master and not an rc."
	if [[ -n "$default" ]]; then
		choice="$(prompt "Version to install [${default}] (tag name, or q to quit): ")"
		choice="${choice:-$default}"
	else
		choice="$(prompt "Version to install (tag name, or q to quit): ")"
	fi

	if [[ -z "$choice" || "$choice" == "q" || "$choice" == "Q" ]]; then
		echo "Aborted. Nothing was changed."
		exit 0
	fi

	if ! git rev-parse -q --verify "refs/tags/${choice}" >/dev/null; then
		echo "Unknown tag: ${choice}" >&2
		echo "Use one of the names listed above." >&2
		exit 1
	fi

	if is_prerelease "$choice"; then
		echo
		echo "Warning: ${choice} is a pre-release."
		confirm_pre="$(prompt "Install a pre-release on this server? [y/N]: ")"
		if [[ "${confirm_pre}" != "y" && "${confirm_pre}" != "Y" ]]; then
			echo "Aborted. Nothing was changed."
			exit 0
		fi
	fi

	if [[ "$choice" == "$current" ]]; then
		echo
		echo "Already on ${choice}."
		rebuild="$(prompt "Re-run install, assets, migrations, and cache anyway? [y/N]: ")"
		if [[ "${rebuild}" != "y" && "${rebuild}" != "Y" ]]; then
			echo "Aborted. Nothing was changed."
			exit 0
		fi
		SKIP_CHECKOUT=1
	else
		echo
		echo "Will discard tracked local changes and check out tag ${choice}."
		confirm="$(prompt "Proceed? [y/N]: ")"
		if [[ "${confirm}" != "y" && "${confirm}" != "Y" ]]; then
			echo "Aborted. Nothing was changed."
			exit 0
		fi
	fi

	echo
	echo "Installing ${choice}..."
	perform_update "$choice"

	echo
	echo "Done. Running $(current_version)."
}

# Run from functions only, and leave on the line that calls them: the checkout
# replaces this file while bash is still reading it.
if [[ -n "$VER" ]]; then run_unattended; else run_interactive; fi; exit 0
