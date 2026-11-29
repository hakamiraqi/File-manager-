#!/bin/bash
# Run in Oracle Cloud Shell: keeps trying to make a free Ampere A1 server (2 OCPU / 12 GB by default)
# until Oracle has room, then the server installs Masmari by itself (deploy/oracle/install.sh).
#   curl -fsSL <raw url of this file> -o a1.sh && bash a1.sh
# Options: OCPUS=2 MEM=12 DISK=100 TRIES=300 WAIT=60 NAME=masmari-a1 bash a1.sh
set -uo pipefail
OCPUS="${OCPUS:-2}"; MEM="${MEM:-12}"; DISK="${DISK:-100}"
TRIES="${TRIES:-300}"; WAIT="${WAIT:-60}"; NAME="${NAME:-masmari-a1}"
REPO="${REPO:-hakamiraqi/File-manager-}"
SCRIPT_REF="${SCRIPT_REF:-claude/project-thread-rl5c8l}"
SHAPE=VM.Standard.A1.Flex
[ -n "${OCI_TENANCY:-}" ] || { echo "شغّل هذا داخل Oracle Cloud Shell." >&2; exit 1; }
C="${COMPARTMENT:-$OCI_TENANCY}"

existing=$(oci compute instance list -c "$C" --all --display-name "$NAME" 2>/dev/null | jq -r '[.data[]? | select(."lifecycle-state"=="RUNNING" or ."lifecycle-state"=="PROVISIONING")][0].id // empty')
[ -n "$existing" ] && { echo "السيرفر $NAME موجود من قبل."; new=$existing; }

if [ -z "${new:-}" ]; then
    AD=$(oci iam availability-domain list -c "$C" --query 'data[0].name' --raw-output)
    IMG=$(oci compute image list -c "$C" --operating-system "Canonical Ubuntu" --operating-system-version "24.04" \
          --shape "$SHAPE" --sort-by TIMECREATED --sort-order DESC --all | jq -r '.data[0].id // empty')
    SUBNET="${SUBNET:-$(oci network subnet list -c "$C" --all | jq -r '[.data[] | select(."prohibit-public-ip-on-vnic"==false and ."lifecycle-state"=="AVAILABLE")][0].id // empty')}"
    [ -n "$IMG" ] && [ -n "$SUBNET" ] || { echo "ما لكيت صورة Ubuntu 24.04 أو Public subnet." >&2; exit 1; }
    [ -f ~/.ssh/id_rsa ] || ssh-keygen -q -t rsa -b 4096 -N '' -f ~/.ssh/id_rsa
    cat > /tmp/masmari-a1-userdata.sh <<EOF
#!/bin/bash
su - ubuntu -c 'curl -fsSL https://raw.githubusercontent.com/$REPO/$SCRIPT_REF/deploy/oracle/install.sh -o masmari.sh && MASMARI_BG=1 bash masmari.sh > masmari-install.log 2>&1'
EOF
    echo "أحاول أسوي $NAME: ${OCPUS} معالج / ${MEM}GB رام / ${DISK}GB قرص (كل ${WAIT} ثانية، لحد $TRIES مرة)"
    for i in $(seq 1 "$TRIES"); do
        out=$(oci compute instance launch -c "$C" --availability-domain "$AD" --shape "$SHAPE" \
            --shape-config "{\"ocpus\":$OCPUS,\"memoryInGBs\":$MEM}" --boot-volume-size-in-gbs "$DISK" \
            --subnet-id "$SUBNET" --image-id "$IMG" --display-name "$NAME" --assign-public-ip true \
            --ssh-authorized-keys-file ~/.ssh/id_rsa.pub --user-data-file /tmp/masmari-a1-userdata.sh 2>&1)
        new=$(jq -r '.data.id // empty' <<<"$out" 2>/dev/null)
        [ -n "$new" ] && break
        case "$out" in
            *"Out of host capacity"*|*InternalError*|*TooManyRequests*|*"Too many requests"*)
                echo "$(date +%H:%M) محاولة $i: ماكو مكان بعد، أعيد بعد ${WAIT} ثانية..."; sleep "$WAIT";;
            *)
                echo "خطأ غير متوقع، دزلي صورته:"; echo "$out" | grep -iE '"message"|"code"|error' | head -5; exit 1;;
        esac
    done
    [ -n "${new:-}" ] || { echo "خلصت المحاولات. شغّله مرة ثانية بعدين."; exit 1; }
fi

echo "✅ انطلب السيرفر، أنتظره يشتغل..."
for i in $(seq 1 60); do
    st=$(oci compute instance get --instance-id "$new" | jq -r '.data."lifecycle-state"')
    [ "$st" = RUNNING ] && break; sleep 10
done
NEWIP=$(oci compute instance list-vnics --instance-id "$new" | jq -r '.data[0]."public-ip"')
echo "السيرفر $NAME شغال ✅  IP: $NEWIP"
echo "التنصيب يمشي لحاله على السيرفر. الموقع راح يكون: https://masmari.${NEWIP//./-}.sslip.io"
echo "سجل التنصيب:  ssh -o StrictHostKeyChecking=accept-new ubuntu@$NEWIP tail -f masmari-install.log"
