# Sourced by install.sh. Each reinstall moves the running panel aside to <prefix>/panel.old.<time> before the new one takes its place, and
# nothing removed them, so a server that is updated often kept a full copy of the panel per update.

# nv_prune_old_panels <prefix> <keep>: delete all but the newest <keep> folders named panel.old.<digits> in <prefix>; prints what it removed.
# Only folders of exactly that form are touched (never a link, never another name).
nv_prune_old_panels() {
    local prefix=$1 keep=${2:-1} d n=0
    [[ -d $prefix ]] || return 0
    [[ $keep =~ ^[0-9]+$ ]] || keep=1
    while IFS= read -r d; do
        n=$((n + 1))
        ((n > keep)) || continue
        [[ -d $d && ! -L $d ]] || continue
        rm -rf -- "$d" && printf '%s\n' "$d"
    done < <(find "$prefix" -maxdepth 1 -type d -regex '.*/panel\.old\.[0-9]+' -printf '%f\n' 2>/dev/null | sort -t. -k3,3nr | sed "s|^|$prefix/|")
}
