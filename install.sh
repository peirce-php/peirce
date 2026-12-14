#!/bin/sh
# Installs the global `peirce` command (D47):
#
#   curl -fsSL https://raw.githubusercontent.com/peirce-php/peirce/main/install.sh | sh
#
# It clones Peirce into ~/.peirce (or updates the clone already there), links ~/.peirce/peirce into ~/.local/bin, and,
# if that directory is not in the PATH, adds one line to the startup file of your shell. Run it again to update.
# Environment: PEIRCE_HOME (the clone, default ~/.peirce), PEIRCE_BIN (default ~/.local/bin), PEIRCE_REPOSITORY.
# Linux and macOS, or Windows inside WSL: Peirce needs a Unix system (POSIX processes, tar, ssh), and this script a
# POSIX sh, whatever the user's own shell is.
#
# Everything is inside main(), called on the last line: a download cut halfway runs nothing.

set -eu

main() {
    repository=${PEIRCE_REPOSITORY:-https://github.com/peirce-php/peirce.git}
    home=${PEIRCE_HOME:-$HOME/.peirce}
    bin=${PEIRCE_BIN:-$HOME/.local/bin}

    command -v git > /dev/null 2>&1 || fail "git is needed: install it first."

    if [ -d "$home/.git" ]; then
        say "Updating $home"
        git -C "$home" pull --quiet --ff-only || fail "$home has local changes: update it by hand (git -C $home pull)."
    elif [ -e "$home" ]; then
        fail "$home exists and is not a clone of Peirce: move it, or set PEIRCE_HOME."
    else
        say "Cloning Peirce into $home"
        git clone --quiet "$repository" "$home"
    fi

    mkdir -p "$bin"
    ln -sfn "$home/peirce" "$bin/peirce"
    say "Linked $bin/peirce"

    case ":${PATH:-}:" in
        *":$bin:"*) ;;
        *) add_to_path "$bin" ;;
    esac

    if ! command -v frankenphp > /dev/null 2>&1; then
        say ""
        say "peirce runs on FrankenPHP, which is not in your PATH: https://frankenphp.dev/docs/#standalone-binary"
    fi
    say ""
    say "Peirce $(cat "$home/VERSION") is installed. Next: peirce new myblog --with blog"
}

# Adds $1 to the PATH in the startup file of the user's shell, once.
add_to_path() {
    case "$(basename "${SHELL:-sh}")" in
        zsh) file=${ZDOTDIR:-$HOME}/.zshrc; line="export PATH=\"$1:\$PATH\"" ;;
        bash) file=$HOME/.bashrc; line="export PATH=\"$1:\$PATH\"" ;;
        fish) file=$HOME/.config/fish/config.fish; line="fish_add_path \"$1\"" ;;
        *) file=$HOME/.profile; line="export PATH=\"$1:\$PATH\"" ;;
    esac
    if [ -f "$file" ] && grep -qxF "$line" "$file"; then
        say "$file already adds $1 to the PATH: open a new terminal."
        return
    fi
    mkdir -p "$(dirname "$file")"
    printf '\n# Peirce\n%s\n' "$line" >> "$file"
    say "Added to $file: $line"
    say "Open a new terminal, or run it now, to use peirce."
}

say() {
    printf '%s\n' "$1"
}

fail() {
    printf 'peirce install: %s\n' "$1" >&2
    exit 1
}

main "$@"
