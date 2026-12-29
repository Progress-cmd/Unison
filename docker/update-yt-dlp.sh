#!/bin/sh
# Garde yt-dlp à jour entre deux reconstructions de l'image : YouTube change, et une version de deux
# mois ne sait plus télécharger. Lancé par l'entrypoint du worker, qui redémarre toutes les heures ;
# il ne cherche une nouvelle version qu'une fois par jour.
#
#   update-yt-dlp.sh <dossier>    le dossier est partagé avec l'app, qui y lit la version
#
# Ne bloque jamais le worker : sans réseau, la version déjà là continue de servir. yt-dlp télécharge
# lui-même sa nouvelle version sur GitHub et vérifie son empreinte (-U).
dir="$1"
image=/usr/local/bin/yt-dlp
current="$dir/yt-dlp"
checked="$dir/.yt-dlp-verifie"
new="$dir/.yt-dlp-nouveau"

version() { timeout 30 "$1" --version 2>/dev/null; }

# Celle de l'image, quand elle est plus récente (reconstruite) ou que l'autre ne marche pas.
ours=$(version "$image")
theirs=$( [ -x "$current" ] && version "$current" )
newest=$(printf '%s\n%s\n' "$ours" "$theirs" | sort | tail -n 1)

if [ -n "$ours" ] && [ "$theirs" != "$newest" ]; then
    cp "$image" "$new" && chmod 755 "$new" && mv "$new" "$current"
    rm -f "$checked"
fi

[ -n "$(find "$checked" -mmin -1440 2>/dev/null)" ] && exit 0
[ -x "$current" ] || exit 0

# Sur une copie : elle ne prend la place de l'autre que si elle démarre.
cp "$current" "$new" || exit 0

if timeout 120 "$new" -U >/dev/null 2>&1 && [ -n "$(version "$new")" ]; then
    mv "$new" "$current"
    touch "$checked"
    echo "yt-dlp : version $(version "$current")"
else
    rm -f "$new"
    echo "yt-dlp : mise à jour impossible, nouvel essai au prochain démarrage du worker" >&2
fi
