#!/bin/bash
# Run in Oracle Cloud Shell. Moves the "keep trying to make the A1 server" loop (a1.sh) onto the
# small Masmari server, so it keeps trying day and night without Cloud Shell staying open.
# It makes an API key for your Oracle user (Cloud Shell can't lend its own login), copies it to the
# small server, installs the OCI command line tool there and starts a1.sh in the background.
#   curl -fsSL <raw url of this file> -o a1s.sh && bash a1s.sh
# Check later:  ssh ubuntu@<small server ip> tail -5 a1.log
set -euo pipefail
REPO="${REPO:-hakamiraqi/File-manager-}"
SCRIPT_REF="${SCRIPT_REF:-claude/project-thread-rl5c8l}"
[ -n "${OCI_TENANCY:-}" ] || { echo "Run this inside Oracle Cloud Shell." >&2; exit 1; }
C="${COMPARTMENT:-$OCI_TENANCY}"
REGION="${OCI_REGION:-$(oci iam region-subscription list | jq -r '.data[] | select(."is-home-region") | ."region-name"')}"

echo "== Finding the small server..."
MID=$(oci compute instance list -c "$C" --lifecycle-state RUNNING --all | jq -r '[.data[] | select(.shape=="VM.Standard.E2.1.Micro")][0].id // empty')
[ -n "$MID" ] || { echo "No running small (Micro) server found." >&2; exit 1; }
MIP=$(oci compute instance list-vnics --instance-id "$MID" | jq -r '.data[0]."public-ip"')
echo "Small server: $MIP"

echo "== Looking up the A1 settings..."
AD=$(oci iam availability-domain list -c "$C" --query 'data[0].name' --raw-output)
IMG=$(oci compute image list -c "$C" --operating-system "Canonical Ubuntu" --operating-system-version "24.04" \
      --shape VM.Standard.A1.Flex --sort-by TIMECREATED --sort-order DESC --all | jq -r '.data[0].id // empty')
SUBNET=$(oci network subnet list -c "$C" --all | jq -r '[.data[] | select(."prohibit-public-ip-on-vnic"==false and ."lifecycle-state"=="AVAILABLE")][0].id // empty')
[ -n "$IMG" ] && [ -n "$SUBNET" ] || { echo "No Ubuntu 24.04 ARM image or public subnet found." >&2; exit 1; }

D=~/.oci/masmari; mkdir -p "$D"; chmod 700 "$D"
if [ ! -f "$D/config" ]; then
    echo "== Making an API key for your Oracle user..."
    U="${OCI_CS_USER_OCID:-}"
    if [ -z "$U" ]; then
        users=$(oci iam user list -c "$OCI_TENANCY" --all)
        if [ "$(jq '.data | length' <<<"$users")" = 1 ]; then U=$(jq -r '.data[0].id' <<<"$users")
        else U=$(jq -r '[.data[] | select((.email // "" | test("hakamiraqi";"i")) or (.name | test("hakamiraqi";"i")))][0].id // empty' <<<"$users"); fi
    fi
    [ -n "$U" ] || { echo "Could not find your user id. Send a screenshot." >&2; exit 1; }
    [ -f "$D/key.pem" ] || { openssl genrsa -out "$D/key.pem" 2048 2>/dev/null; chmod 600 "$D/key.pem"; }
    openssl rsa -in "$D/key.pem" -pubout -out "$D/key_public.pem" 2>/dev/null
    FP=$(oci iam user api-key upload --user-id "$U" --key-file "$D/key_public.pem" | jq -r '.data.fingerprint')
    [ -n "$FP" ] && [ "$FP" != null ] || { echo "Oracle refused the API key (a user can have at most 3). Send a screenshot." >&2; exit 1; }
    printf '[DEFAULT]\nuser=%s\nfingerprint=%s\ntenancy=%s\nregion=%s\nkey_file=/home/ubuntu/.oci/key.pem\n' \
        "$U" "$FP" "$OCI_TENANCY" "$REGION" > "$D/config"
    echo "API key added. Waiting a minute for Oracle to accept it..."; sleep 60
fi

echo "== Copying to the small server and starting the loop there..."
SSHO="-o StrictHostKeyChecking=accept-new -o ConnectTimeout=20"
ssh $SSHO "ubuntu@$MIP" 'mkdir -p ~/.oci && chmod 700 ~/.oci'
scp -q $SSHO "$D/config" "ubuntu@$MIP:.oci/config"
scp -q $SSHO "$D/key.pem" "ubuntu@$MIP:.oci/key.pem"
scp -q $SSHO ~/.ssh/id_rsa.pub "ubuntu@$MIP:a1-key.pub"
ssh $SSHO "ubuntu@$MIP" bash -s <<EOF
set -e
chmod 600 ~/.oci/config ~/.oci/key.pem
if [ ! -x ~/ocienv/bin/oci ]; then
    echo "Installing the OCI tool on the server (a few minutes)..."
    sudo apt-get update -qq && sudo DEBIAN_FRONTEND=noninteractive apt-get install -y -qq jq python3-venv >/dev/null
    python3 -m venv ~/ocienv && ~/ocienv/bin/pip install -q oci-cli
fi
curl -fsSL https://raw.githubusercontent.com/$REPO/$SCRIPT_REF/deploy/oracle/a1.sh -o ~/a1.sh
pkill -f 'bash /home/ubuntu/a1.sh' || true
PATH=\$HOME/ocienv/bin:\$PATH OCI_CLI_SUPPRESS_FILE_PERMISSIONS_WARNING=True OCI_TENANCY='$OCI_TENANCY' \
  AD='$AD' IMG='$IMG' SUBNET='$SUBNET' SSH_PUB=\$HOME/a1-key.pub TRIES=10000 WAIT=60 \
  nohup bash /home/ubuntu/a1.sh > ~/a1.log 2>&1 < /dev/null &
sleep 40
tail -n 6 ~/a1.log
EOF
echo
echo "DONE: the A1 loop now runs on the small server ($MIP), even with Cloud Shell closed."
echo "Check it any time:  ssh ubuntu@$MIP tail -5 a1.log"
