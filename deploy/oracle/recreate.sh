#!/bin/bash
# Run in Oracle Cloud Shell when the instance was made WITHOUT an SSH key (nothing can log in to it):
#   curl -fsSL <raw url of this file> -o r.sh && bash r.sh <public ip of the old instance>
# It deletes that instance (and its boot disk) and makes the same one again (same shape, image,
# subnet, name) with Cloud Shell's SSH key, and the new server installs Masmari by itself on first
# boot (deploy/oracle/install.sh). The public IP changes; the new one is printed.
set -euo pipefail
IP="${1:?give the old instance public IP}"
REPO="${REPO:-hakamiraqi/File-manager-}"
SCRIPT_REF="${SCRIPT_REF:-claude/project-thread-rl5c8l}"
[ -n "${OCI_TENANCY:-}" ] || { echo "شغّل هذا داخل Oracle Cloud Shell." >&2; exit 1; }

echo "== أدور على السيرفر $IP ..."
comps=$( { echo "$OCI_TENANCY"; oci iam compartment list --compartment-id "$OCI_TENANCY" --compartment-id-in-subtree true --all --query 'data[?"lifecycle-state"==`ACTIVE`].id' --raw-output 2>/dev/null | jq -r '.[]?' || true; } )
INST=""; VNIC=""
for c in $comps; do
    for id in $(oci compute instance list -c "$c" --all --lifecycle-state RUNNING --query 'data[].id' --raw-output 2>/dev/null | jq -r '.[]?'); do
        v=$(oci compute instance list-vnics --instance-id "$id" 2>/dev/null | jq -c --arg ip "$IP" '.data[]? | select(."public-ip"==$ip)' || true)
        [ -n "$v" ] && { INST=$id; VNIC=$v; break 2; }
    done
done
[ -n "$INST" ] || { echo "ما لكيت سيرفر شغال بهذا الـ IP." >&2; exit 1; }

info=$(oci compute instance get --instance-id "$INST" | jq '.data')
name=$(jq -r '."display-name"' <<<"$info")
comp=$(jq -r '."compartment-id"' <<<"$info")
ad=$(jq -r '."availability-domain"' <<<"$info")
shape=$(jq -r '.shape' <<<"$info")
img=$(jq -r '."source-details"."image-id"' <<<"$info")
subnet=$(jq -r '."subnet-id"' <<<"$VNIC")
shape_cfg=()
case "$shape" in *Flex*) shape_cfg=(--shape-config "$(jq -c '{ocpus: ."shape-config".ocpus, memoryInGBs: ."shape-config"."memory-in-gbs"}' <<<"$info")");; esac
echo "السيرفر: $name | $shape"

[ -f ~/.ssh/id_rsa ] || ssh-keygen -q -t rsa -b 4096 -N '' -f ~/.ssh/id_rsa
cat > /tmp/masmari-userdata.sh <<EOF
#!/bin/bash
su - ubuntu -c 'curl -fsSL https://raw.githubusercontent.com/$REPO/$SCRIPT_REF/deploy/oracle/install.sh -o masmari.sh && MASMARI_BG=1 bash masmari.sh > masmari-install.log 2>&1'
EOF

echo "== أحذف السيرفر القديم (دقيقة أو اثنين) ..."
oci compute instance terminate --instance-id "$INST" --preserve-boot-volume false --force \
    --wait-for-state TERMINATED --max-wait-seconds 900 >/dev/null
echo "انحذف."

echo "== أسوي السيرفر الجديد ..."
new=$(oci compute instance launch --compartment-id "$comp" --availability-domain "$ad" --shape "$shape" "${shape_cfg[@]}" \
    --subnet-id "$subnet" --image-id "$img" --display-name "$name" --assign-public-ip true \
    --ssh-authorized-keys-file ~/.ssh/id_rsa.pub --user-data-file /tmp/masmari-userdata.sh \
    --wait-for-state RUNNING --max-wait-seconds 1200 | jq -r '.data.id')
NEWIP=$(oci compute instance list-vnics --instance-id "$new" | jq -r '.data[0]."public-ip"')
echo "السيرفر الجديد شغال ✅  IP الجديد: $NEWIP"
echo "الموقع راح يكون: https://masmari.${NEWIP//./-}.sslip.io"

echo "== أنتظر السيرفر يقلع، وبعدين أعرض سجل التنصيب (يكمل حتى لو سكرت) ..."
for i in $(seq 1 60); do
    ssh -o StrictHostKeyChecking=accept-new -o ConnectTimeout=10 -o BatchMode=yes "ubuntu@$NEWIP" true 2>/dev/null && break
    sleep 10
done
ssh -o StrictHostKeyChecking=accept-new "ubuntu@$NEWIP" '
    for i in $(seq 1 60); do [ -f masmari-install.log ] && break; sleep 5; done
    tail -n +1 -f masmari-install.log | while IFS= read -r l; do echo "$l"; case "$l" in *MASMARI-INSTALL-DONE*) pkill -P $$ tail; exit;; esac; done'
echo "للمتابعة لاحقاً:  ssh ubuntu@$NEWIP tail -f masmari-install.log"
