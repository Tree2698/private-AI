param(
    [string]$Python = 'python',
    [string]$ModelHost = 'https://huggingface.co',
    [string]$PipIndex = 'https://pypi.org/simple'
)
$ErrorActionPreference = 'Stop'
$project = Split-Path $PSScriptRoot -Parent
$venv = Join-Path $project '.venv-rag'
$runtime = Join-Path $venv 'Scripts/python.exe'
if (!(Test-Path -LiteralPath $runtime -PathType Leaf)) {
    & $Python -m venv $venv
    if ($LASTEXITCODE -ne 0) { throw 'Unable to create the RAG Python environment.' }
}
& $runtime -m pip install --only-binary=:all: --index-url $PipIndex -r (Join-Path $project 'workers/requirements-rag.txt')
if ($LASTEXITCODE -ne 0) { throw 'RAG dependency installation failed.' }
$dir = Join-Path $project 'models/multilingual-e5-small'
New-Item -ItemType Directory -Path $dir -Force | Out-Null
$revision = '761b726dd34fb83930e26aab4e9ac3899aa1fa78'
$assets = @(
    @{Remote='onnx/model_quantized.onnx'; Name='model.onnx'; Sha256='F80102D3F2A1229F387D3C81909990D8945513E347B0EAB049F7DE3C6F98C193'},
    @{Remote='tokenizer.json'; Name='tokenizer.json'; Sha256='0B44A9D7B51C3C62626640CDA0E2C2F70FDACDC25BBBD68038369D14EBDF4C39'}
)
foreach ($asset in $assets) {
    $path = Join-Path $dir $asset.Name
    if ((Test-Path -LiteralPath $path -PathType Leaf) -and (Get-FileHash -LiteralPath $path).Hash -eq $asset.Sha256) { continue }
    $temp = $path + '.' + [Guid]::NewGuid().ToString('N') + '.part'
    try {
        $url = $ModelHost.TrimEnd('/') + '/Xenova/multilingual-e5-small/resolve/' + $revision + '/' + $asset.Remote
        Invoke-WebRequest -Uri $url -OutFile $temp -TimeoutSec 300
        if ((Get-FileHash -LiteralPath $temp).Hash -ne $asset.Sha256) { throw "Checksum mismatch for $($asset.Name)." }
        Move-Item -LiteralPath $temp -Destination $path -Force
    } finally {
        if (Test-Path -LiteralPath $temp) { Remove-Item -LiteralPath $temp }
    }
}
& $runtime -m pip check
if ($LASTEXITCODE -ne 0) { throw 'RAG Python dependencies are inconsistent.' }
Write-Output 'RAG runtime and model files are ready.'
