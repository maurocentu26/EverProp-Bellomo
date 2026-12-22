#!/usr/bin/env bash
set -euo pipefail

[[ ${DEPLOY_ENV:-} == staging && $# == 0 ]] || exit 1
project=everprop-staging-e2e-data
docker_local() { timeout 10s docker --host unix:///var/run/docker.sock "$@"; }

root=$(docker_local info --format '{{.DockerRootDir}}')
[[ $root == /* && -d $root/volumes ]] || exit 1
volumes=$(docker_local volume ls --format '{{.Name}}' \
    --filter "label=com.docker.compose.project=$project" \
    --filter "label=com.docker.compose.volume=qa_mysql")
total=0
unreferenced=0
count=0
if [[ -n $volumes ]]; then
    while IFS= read -r volume; do
        [[ $volume =~ ^everprop-staging-e2e-data_qa_mysql(_[a-f0-9]{40})?$ ]] || exit 1
        info=$(docker_local volume inspect --format '{{.Driver}}|{{len .Options}}|{{.Mountpoint}}' "$volume")
        expected="$root/volumes/$volume/_data"
        [[ $info == "local|0|$expected" && -d $expected && ! -L $expected && $(realpath -e -- "$expected") == "$expected" ]] || exit 1
        references=$(docker_local ps -aq --filter "volume=$volume")
        bytes=$(timeout 15s nice -n 19 du -s -x -B1 -- "$expected" | cut -f1)
        [[ $bytes =~ ^[0-9]{1,15}$ ]] || exit 1
        total=$((total + bytes))
        count=$((count + 1))
        attached=yes
        if [[ -z $references ]]; then
            attached=no
            unreferenced=$((unreferenced + bytes))
        fi
        printf 'QA MySQL volume=%s allocated_bytes=%s attached=%s\n' "$volume" "$bytes" "$attached"
    done <<< "$volumes"
fi
printf 'QA MySQL volumes=%s allocated_bytes=%s unreferenced_bytes=%s\n' "$count" "$total" "$unreferenced"

revision=cf8a2f5f617d7c66652da653dc064c904ea7f065
mysql_container="$project-mysql-1"
[[ $(cat /opt/everprop-staging/gemini-qa-data/database-active) == "$revision" ]] || exit 0
identity=$(docker_local inspect --format '{{.State.Running}}|{{index .Config.Labels "com.docker.compose.project"}}|{{range .Mounts}}{{if eq .Destination "/var/lib/mysql"}}{{.Name}}{{end}}{{end}}' "$mysql_container")
[[ $identity == "true|$project|${project}_qa_mysql_$revision" ]] || exit 1
qa_runtime=everprop-staging-e2e-runtime
qa_revision=81217d0b27853eae6d5cd025116f8c3448c926f4
for service in api worker panel; do
    identity=$(docker_local inspect --format '{{.State.Health.Status}}|{{index .Config.Labels "com.docker.compose.project"}}|{{index .Config.Labels "org.opencontainers.image.revision"}}|{{len .HostConfig.PortBindings}}' "$qa_runtime-$service-1")
    [[ $identity == "healthy|$qa_runtime|$qa_revision|0" ]] || exit 1
done
printf 'QA active runtime=%s database_revision=%s\n' "$qa_revision" "$revision"
run_file="/opt/everprop-staging/gemini-qa-data/widget-runs/$revision/run-id"
[[ -f $run_file && ! -L $run_file && -O $run_file && $(stat -c %a -- "$run_file") == 600 ]] || exit 1
owner_run=$(cat -- "$run_file")
[[ $owner_run =~ ^[a-f0-9]{32}$ ]] || exit 1
docker_local exec -i -e QA_DIAG_OWNER="$owner_run" "$mysql_container" sh -ec '
    MYSQL_PWD="$MYSQL_PASSWORD" exec mysql --protocol=TCP -h 127.0.0.1 -u everprop_e2e \
      --init-command="SET @qa_owner = 0x${QA_DIAG_OWNER}" --batch --skip-column-names everprop_staging_e2e
' <<'SQL'
START TRANSACTION READ ONLY;
SELECT 'QA scheduled jobs', queue, COUNT(*), SUM(available_at > UNIX_TIMESTAMP())
FROM jobs GROUP BY queue;
SELECT 'QA FAIL-017 validation', input_sequence, status, error_code,
  CASE
    WHEN tool_reason = 'campo no permitido' THEN 'UNEXPECTED_TOOL_FIELD'
    WHEN tool_reason = 'Indicá una sola referencia para la solicitud de visita.' THEN 'MULTIPLE_DESTINATION_FIELDS'
    WHEN tool_reason = 'Indicá property_id o unit_code, uno solo.' THEN 'MULTIPLE_UNIT_FIELDS'
    WHEN tool_reason LIKE '$.preferred_slots%' THEN 'SLOT_SCHEMA'
    WHEN tool_reason LIKE '$.contact_email%' THEN 'EMAIL_SCHEMA'
    WHEN tool_reason LIKE '$.contact_phone%' THEN 'PHONE_SCHEMA'
    WHEN tool_reason LIKE '$.contact_name%' THEN 'CONTACT_NAME_SCHEMA'
    WHEN tool_reason LIKE '$.property_id:%' THEN 'PROPERTY_ID_SCHEMA'
    WHEN tool_reason LIKE '$.unit_code:%' THEN 'UNIT_CODE_SCHEMA'
    WHEN tool_reason LIKE '$.project_id:%' THEN 'PROJECT_ID_SCHEMA'
    WHEN tool_reason LIKE '$.project:%' THEN 'PROJECT_NAME_SCHEMA'
    WHEN tool_reason LIKE 'El código indicado no coincide%' THEN 'UNIT_MISMATCH'
    WHEN tool_reason IS NULL OR tool_reason = '' THEN 'REASON_NOT_RECORDED'
    ELSE 'OTHER_VALIDATION'
  END, COALESCE(SHA2(tool_reason, 256), 'none')
FROM (
  SELECT r.input_sequence, r.status, r.error_code,
    JSON_UNQUOTE(JSON_EXTRACT(r.trace_json, '$.tools[0].reason')) AS tool_reason
  FROM chatbot_runs r JOIN tenants t ON t.id = r.tenant_id
  WHERE t.slug = 'e2e-gemini-staging-slot'
    AND JSON_UNQUOTE(JSON_EXTRACT(t.settings_json, '$.gemini_widget_eval.case_id')) = 'FAIL-017'
    AND r.provider_run_id LIKE 'turn:%'
  ORDER BY r.id DESC LIMIT 2
) AS checked;
SELECT 'QA FAIL-015 route', CASE JSON_UNQUOTE(JSON_EXTRACT(r.trace_json, '$.tools[0].name'))
    WHEN 'mostrar_proyectos' THEN 'mostrar_proyectos'
    WHEN 'buscar_propiedades' THEN 'buscar_propiedades'
    WHEN 'consultar_propiedad' THEN 'consultar_propiedad'
    ELSE 'OTHER_TOOL'
  END AS tool,
  COUNT(*) AS turns,
  SUM(JSON_LENGTH(JSON_EXTRACT(r.trace_json, '$.tools')) = 1) AS single_tool_turns,
  SUM(r.status = 'SUCCEEDED' AND r.decision = 'REPLY') AS replies,
  SUM(JSON_UNQUOTE(JSON_EXTRACT(t.settings_json, '$.gemini_widget_eval.read_fault.failures')) = '0') AS no_read_fault
FROM chatbot_runs r JOIN tenants t ON t.id = r.tenant_id
WHERE t.slug LIKE 'e2e-gemini-%'
  AND JSON_UNQUOTE(JSON_EXTRACT(t.settings_json, '$.gemini_widget_staging.run')) = LOWER(HEX(@qa_owner))
  AND JSON_UNQUOTE(JSON_EXTRACT(t.settings_json, '$.gemini_widget_eval.case_id')) = 'FAIL-015'
  AND r.provider_run_id LIKE 'turn:%'
  AND r.started_at >= '2026-12-22 10:24:09' AND r.started_at < '2026-12-22 10:27:05'
GROUP BY tool;
ROLLBACK;
SQL
