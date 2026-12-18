# EVP-300: despliega EverProp en el VPS Hostinger desde Windows. Ver deploy/vps/README.md.
#   .\deploy\vps\deploy.ps1 plan   -Target all            # revisa sin tocar nada
#   .\deploy\vps\deploy.ps1 deploy -Target api -Ref origin/main
#   .\deploy\vps\deploy.ps1 rollback -Target panel
#   .\deploy\vps\deploy.ps1 status
param(
    [Parameter(Mandatory)][ValidateSet('plan', 'deploy', 'rollback', 'status')][string]$Action,
    [ValidateSet('api', 'panel', 'all')][string]$Target = 'all',
    [string]$Ref = 'origin/main',
    [string]$VpsHost = 'everprop-vps'
)
$ErrorActionPreference = 'Stop'
# Continue: en PowerShell 5.1, con Stop, cualquier línea de stderr de un ejecutable corta el script.
function Invoke-Native { $ErrorActionPreference = 'Continue'; & $args[0] @($args | Select-Object -Skip 1); if ($LASTEXITCODE) { throw "$($args[0]) salio con $LASTEXITCODE" } }

$root = (git rev-parse --show-toplevel).Trim()
$work = "/tmp/everprop-deploy"
$tmp = Join-Path ([IO.Path]::GetTempPath()) 'everprop-deploy'
New-Item -ItemType Directory -Force $tmp | Out-Null

# El kit (este script y remote-deploy.sh) sale de lo commiteado en esta rama; el código, de -Ref.
Invoke-Native git -C $root archive -o "$tmp\kit.tar" HEAD deploy/vps
$remoteArgs = $Action
if ($Action -in 'plan', 'deploy') {
    Invoke-Native git -C $root fetch -q origin
    $sha = (git -C $root rev-parse --short=7 "$Ref^{commit}").Trim()
    Write-Host "codigo: $Ref = $sha"  # ASCII: PowerShell 5.1 lee el .ps1 sin BOM como ANSI
    Invoke-Native git -C $root archive -o "$tmp\code.tar" $sha everprop-api everprop-public
    $remoteArgs = "$Action $work/code-$sha.tar $sha $Target"
} elseif ($Action -eq 'rollback') {
    $remoteArgs = "rollback $Target"
}

Invoke-Native ssh -o BatchMode=yes $VpsHost "rm -rf $work && mkdir -p $work"
Invoke-Native scp -q "$tmp\kit.tar" "${VpsHost}:$work/kit.tar"
if ($sha) { Invoke-Native scp -q "$tmp\code.tar" "${VpsHost}:$work/code-$sha.tar" }
# El script remoto corre desacoplado de la sesión SSH (setsid) y escribe su log: si se corta la conexión,
# el deploy termina igual. Acá solo se sigue el log; el resultado sale de la línea EXIT= del final.
Invoke-Native ssh -o BatchMode=yes $VpsHost "cd $work && tar -xf kit.tar && (sudo setsid bash -c 'bash deploy/vps/remote-deploy.sh $remoteArgs; echo EXIT=`$?' > run.log 2>&1 < /dev/null & echo `$! > run.pid)"
Invoke-Native ssh -o BatchMode=yes $VpsHost "cd $work && tail -n +1 -f --pid=`$(cat run.pid) run.log && grep -qx EXIT=0 run.log"
Remove-Item -Recurse -Force $tmp
