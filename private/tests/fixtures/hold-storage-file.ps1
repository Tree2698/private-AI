param([string]$Path,[string]$Other='',[ValidateSet('None','Delete')][string]$Share='None')
$ErrorActionPreference='Stop'
$sharing=[IO.FileShare]::$Share
$a=[IO.File]::Open($Path,[IO.FileMode]::Open,[IO.FileAccess]::Read,$sharing);$b=$null
try{if($Other){$b=[IO.File]::Open($Other,[IO.FileMode]::Open,[IO.FileAccess]::Read,$sharing)};[Console]::WriteLine('READY');$null=[Console]::ReadLine()}finally{if($b){$b.Dispose()};$a.Dispose()}
