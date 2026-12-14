#!/bin/sh
set -eu
ROOT=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
DIR="$FS_PREFIX/flashdata/plugins_data/cbilling_media_library_test/movie_suppliers"
mkdir -p "$DIR"
cat > "$DIR/cbml_library.tmp" <<EOF
{"caption":"cbilling Media Library","plugin":"cbilling_media_library_test","bin":"$ROOT/bin/supplier.sh","supported_video_types":"video","server_managed":false,"playback_type":"stream_special","play_action":{"handler_string_id":"plugin_handle_user_input","data":{"operation_timeout":30000},"params":{"handler_id":"cbml","control_id":"play_native"},"plugin_name":"cbilling_media_library_test"}}
EOF
mv "$DIR/cbml_library.tmp" "$DIR/cbml_library"
