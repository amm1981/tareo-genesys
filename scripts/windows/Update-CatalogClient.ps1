[CmdletBinding()]
param([Parameter(Mandatory=$true)][string]$ComputerName, [string]$ProjectRoot = 'C:\Apps\GET_Genesys')
$ErrorActionPreference = 'Stop'
$root = (Resolve-Path -LiteralPath $ProjectRoot).Path
$client = Join-Path $root 'client'
$taskName = 'GET_Genesys-Daily'
function Assert-ClientIdle {
    $task = Get-ScheduledTask -TaskName $taskName -TaskPath '\' -ErrorAction Stop
    if ($task.State -ne 'Ready' -or ($task.Actions.Arguments -join ' ') -notlike "*$root\scripts\windows\Invoke-AutoSync.ps1*") {
        throw 'Revisar la tarea diaria, su estado y ruta.'
    }
    $next = ($task | Get-ScheduledTaskInfo).NextRunTime
    if (!$next -or $next -le (Get-Date).AddMinutes(10)) { throw 'Revisar horario o esperar a que termine la tarea.' }
    $state = Get-Content -LiteralPath (Join-Path $client '.automation\spwconsumomes-v1\state.json') -Raw -Encoding UTF8 | ConvertFrom-Json
    if ($state.pending) { throw 'Existe una transferencia pendiente. Conservar el estado y revisarla antes de cambiar de version.' }
}
if ($env:COMPUTERNAME -ne $ComputerName) { throw 'Equipo incorrecto.' }
$node = (Get-Command node.exe -ErrorAction Stop).Source
$stamp = [guid]::NewGuid().ToString('N')
$stage = "dist-next-$stamp"
$previous = "dist-prev-$stamp"
Push-Location -LiteralPath $client
try {
    Assert-ClientIdle
    foreach ($path in @('dist','node_modules','src')) {
        $item = Get-Item -LiteralPath $path -Force
        if (!$item.PSIsContainer -or ($item.Attributes -band [IO.FileAttributes]::ReparsePoint)) { throw "Ruta invalida: $path" }
    }
    # El lockfile no cambia en esta entrega. Reutilizar las dependencias instaladas.
    if ((Get-FileHash -LiteralPath 'package-lock.json').Hash -ne '4f14d06ce084e72f02176030bb61a16d446d2660233130c095a5176b3bfc7d98') { throw 'Lockfile inesperado.' }
    & $node node_modules/typescript/bin/tsc -p tsconfig.json --outDir $stage
    if ($LASTEXITCODE -ne 0) { throw 'Fallo la compilacion. Se conserva dist.' }
    & $node "$stage/check-deployment.js"
    if ($LASTEXITCODE -ne 0) { throw 'No se valido el VPS, el estado o CASABLANCA. Se conserva dist.' }
    Assert-ClientIdle
    Rename-Item -LiteralPath 'dist' -NewName $previous
    try {
        Rename-Item -LiteralPath $stage -NewName 'dist'
        & $node dist/auto.js daily --plan
        if ($LASTEXITCODE -ne 0) { throw 'Fallo la prueba de planificacion.' }
    } catch {
        if (Test-Path -LiteralPath 'dist') { Rename-Item -LiteralPath 'dist' -NewName "dist-failed-$stamp" }
        Rename-Item -LiteralPath $previous -NewName 'dist'
        throw
    }
    Write-Output "Cliente actualizado sin envios. Version anterior en $client\$previous"
    Get-ScheduledTaskInfo -TaskName $taskName -TaskPath '\' | Select-Object LastRunTime, LastTaskResult, NextRunTime
} finally { Pop-Location }
