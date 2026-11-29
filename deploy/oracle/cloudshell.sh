#!/bin/bash
# Run in Oracle Cloud Shell (no setup needed there):
#   curl -fsSL <raw url of this file> -o m.sh && bash m.sh 145.241.127.135
# 1. Finds the instance with that public IP and shows its shape, image and SSH key.
# 2. Opens TCP 80 and 443 in its subnet's security list (keeps every existing rule).
# 3. If Cloud Shell's SSH key is on the instance, starts deploy/oracle/install.sh on it.
set -euo pipefail
IP="${1:-145.241.127.135}"
REPO="${REPO:-hakamiraqi/File-manager-}"
SCRIPT_REF="${SCRIPT_REF:-claude/project-thread-rl5c8l}"
[ -n "${OCI_TENANCY:-}" ] || { echo "شغّل هذا داخل Oracle Cloud Shell." >&2; exit 1; }

echo "== أدور على السيرفر صاحب الـ IP $IP ..."
comps=$( { echo "$OCI_TENANCY"; oci iam compartment list --compartment-id "$OCI_TENANCY" --compartment-id-in-subtree true --all --query 'data[?"lifecycle-state"==`ACTIVE`].id' --raw-output 2>/dev/null | jq -r '.[]?' || true; } )
INST=""; VNIC=""
for c in $comps; do
    for id in $(oci compute instance list -c "$c" --all --lifecycle-state RUNNING --query 'data[].id' --raw-output 2>/dev/null | jq -r '.[]?'); do
        v=$(oci compute instance list-vnics --instance-id "$id" 2>/dev/null | jq -c --arg ip "$IP" '.data[]? | select(."public-ip"==$ip)' || true)
        [ -n "$v" ] && { INST=$id; VNIC=$v; break 2; }
    done
done
[ -n "$INST" ] || { echo "ما لكيت سيرفر شغال بهذا الـ IP. تأكد إنه Running وإن الـ IP صحيح." >&2; exit 1; }

info=$(oci compute instance get --instance-id "$INST" | jq '.data')
name=$(jq -r '."display-name"' <<<"$info")
shape=$(jq -r '.shape' <<<"$info")
ocpu=$(jq -r '."shape-config".ocpus' <<<"$info"); mem=$(jq -r '."shape-config"."memory-in-gbs"' <<<"$info")
img=$(jq -r '."source-details"."image-id" // empty' <<<"$info")
os=""; [ -n "$img" ] && os=$(oci compute image get --image-id "$img" 2>/dev/null | jq -r '.data."operating-system" + " " + .data."operating-system-version"' || true)
echo "السيرفر: $name | $shape | ${ocpu} OCPU / ${mem} GB | ${os:-unknown image}"

echo "== فتح البورتات 80 و 443 ..."
subnet=$(jq -r '."subnet-id"' <<<"$VNIC")
nsgs=$(jq -r '."nsg-ids" | length' <<<"$VNIC")
[ "$nsgs" != 0 ] && echo "ملاحظة: السيرفر عليه Network Security Group، إذا ما اشتغل الموقع لازم نفتح البورتات بيها هم."
camel='def camel: if type=="object" then with_entries(.key |= (split("-") | .[0] + ([.[1:][] | (.[:1]|ascii_upcase) + .[1:]] | join(""))) | .value |= camel) elif type=="array" then map(camel) else . end;'
for sl in $(oci network subnet get --subnet-id "$subnet" | jq -r '.data."security-list-ids"[]'); do
    rules=$(oci network security-list get --security-list-id "$sl" | jq '.data."ingress-security-rules"')
    add='[]'
    for p in 80 443; do
        has=$(jq --argjson p "$p" '[.[] | select(.protocol=="all" or (.protocol=="6" and .source=="0.0.0.0/0" and (."tcp-options"==null or (."tcp-options"."destination-port-range"==null) or (."tcp-options"."destination-port-range".min<=$p and ."tcp-options"."destination-port-range".max>=$p))))] | length' <<<"$rules")
        if [ "$has" = 0 ]; then
            add=$(jq --argjson p "$p" '. + [{"protocol":"6","source":"0.0.0.0/0","sourceType":"CIDR_BLOCK","isStateless":false,"description":"Masmari web","tcpOptions":{"destinationPortRange":{"min":$p,"max":$p}}}]' <<<"$add")
        fi
    done
    if [ "$(jq length <<<"$add")" = 0 ]; then
        echo "مفتوحة من قبل."
    else
        jq "$camel"' camel | map(del(.. | select(. == null))) + $add' --argjson add "$add" <<<"$rules" > /tmp/masmari-rules.json
        oci network security-list update --security-list-id "$sl" --ingress-security-rules file:///tmp/masmari-rules.json --force >/dev/null
        echo "انفتحت ✅"
    fi
    break   # the first (default) security list is enough
done

echo "== مفتاح SSH ..."
user=ubuntu; case "$os" in *Oracle*|*oracle*) user=opc;; esac
keys=$(jq -r '.metadata.ssh_authorized_keys // ""' <<<"$info")
[ -f ~/.ssh/id_rsa ] || ssh-keygen -q -t rsa -b 4096 -N '' -f ~/.ssh/id_rsa
mine=$(awk '{print $2}' ~/.ssh/id_rsa.pub)
if [ -n "$keys" ] && grep -q -- "$mine" <<<"$keys"; then
    echo "مفتاح الـ Cloud Shell موجود على السيرفر ✅ — أبدي التنصيب."
    [ "$user" = ubuntu ] || { echo "الصورة مو Ubuntu ($os). التنصيب يحتاج Ubuntu." >&2; exit 1; }
    ssh -o StrictHostKeyChecking=accept-new -o ConnectTimeout=20 "$user@$IP" \
        "curl -fsSL https://raw.githubusercontent.com/$REPO/$SCRIPT_REF/deploy/oracle/install.sh -o masmari.sh && bash masmari.sh"
else
    echo "مفتاح الـ Cloud Shell مو على السيرفر."
    echo "المفاتيح اللي عليه: $(awk '{print $NF}' <<<"$keys" | tr '\n' ' ')"
    echo "ارفع ملف المفتاح الخاص (.key) اللي نزلته وقت صنعت السيرفر: قائمة Cloud Shell (⚙) ← Upload، وبعدين:"
    echo "  chmod 600 ~/*.key && ssh -i ~/*.key $user@$IP"
    echo "  curl -fsSL https://raw.githubusercontent.com/$REPO/$SCRIPT_REF/deploy/oracle/install.sh -o masmari.sh && bash masmari.sh"
fi
