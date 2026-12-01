$ErrorActionPreference='Stop'
$taskProject=Split-Path -Parent $PSScriptRoot
$taskModules=Join-Path $taskProject 'vendor-js/node_modules'
$taskPublic=Join-Path (Split-Path -Parent $taskProject) 'web/assets/vendor'
$taskVersions=@{'pdfjs-dist'='6.5.438';'docx-preview'='0.4.1';'jszip'='3.10.2'}
foreach($taskPackage in $taskVersions.Keys){
    $taskMetadata=Get-Content -LiteralPath (Join-Path $taskModules "$taskPackage/package.json") -Raw | ConvertFrom-Json
    if($taskMetadata.version -ne $taskVersions[$taskPackage]){throw "Unexpected $taskPackage version. Run npm ci in vendor-js first."}
}
New-Item -ItemType Directory -Force -Path "$taskPublic/pdfjs/decoders","$taskPublic/docx" | Out-Null
Copy-Item -LiteralPath "$taskModules/pdfjs-dist/build/pdf.min.mjs" -Destination "$taskPublic/pdfjs/pdf.min.js" -Force
Copy-Item -LiteralPath "$taskModules/pdfjs-dist/build/pdf.worker.min.mjs" -Destination "$taskPublic/pdfjs/pdf.worker.min.js" -Force
Copy-Item -LiteralPath "$taskModules/pdfjs-dist/cmaps","$taskModules/pdfjs-dist/standard_fonts" -Destination "$taskPublic/pdfjs" -Recurse -Force
Copy-Item -LiteralPath "$taskModules/pdfjs-dist/wasm/jbig2_nowasm_fallback.js","$taskModules/pdfjs-dist/wasm/openjpeg_nowasm_fallback.js" -Destination "$taskPublic/pdfjs/decoders" -Force
Copy-Item -LiteralPath "$taskModules/docx-preview/dist/docx-preview.min.js","$taskModules/jszip/dist/jszip.min.js" -Destination "$taskPublic/docx" -Force
$taskNotices="Private AI document preview third-party notices`n`nPDF.js / pdfjs-dist 6.5.438`nhttps://github.com/mozilla/pdf.js`n"+[IO.File]::ReadAllText("$taskModules/pdfjs-dist/LICENSE")
$taskNotices+="`n`nDOCX Preview 0.4.1`nhttps://github.com/VolodymyrBaydalka/docxjs`n"+[IO.File]::ReadAllText("$taskModules/docx-preview/LICENSE")
$taskNotices+="`n`nJSZip 3.10.2 - MIT license alternative selected`nhttps://github.com/Stuk/jszip`n"+([IO.File]::ReadAllText("$taskModules/jszip/LICENSE.markdown").Split('GPL version 3')[0])
foreach($taskLicense in @('standard_fonts/LICENSE_FOXIT','standard_fonts/LICENSE_LIBERATION','wasm/LICENSE_JBIG2','wasm/LICENSE_OPENJPEG','wasm/LICENSE_PDFJS_JBIG2','wasm/LICENSE_PDFJS_OPENJPEG')){
    $taskNotices+="`n`nPDF.js bundled $taskLicense`n"+[IO.File]::ReadAllText("$taskModules/pdfjs-dist/$taskLicense")
}
[IO.File]::WriteAllText("$taskPublic/THIRD-PARTY-NOTICES.txt",$taskNotices,[Text.UTF8Encoding]::new($false))
$taskManifest=foreach($taskPath in @('pdfjs/pdf.min.js','pdfjs/pdf.worker.min.js','pdfjs/decoders/jbig2_nowasm_fallback.js','pdfjs/decoders/openjpeg_nowasm_fallback.js','docx/docx-preview.min.js','docx/jszip.min.js')){
    [pscustomobject]@{path=$taskPath;sha256=(Get-FileHash -LiteralPath "$taskPublic/$taskPath" -Algorithm SHA256).Hash.ToLowerInvariant()}
}
$taskManifest | ConvertTo-Json | Set-Content -LiteralPath (Join-Path $taskProject 'docs/document-preview-asset-hashes.json') -Encoding utf8
Write-Output 'Pinned document preview runtime and license notices synchronized.'
