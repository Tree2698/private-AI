param(
    [Parameter(Mandatory)]
    [ValidateSet('text_stats', 'format_json', 'csv_stats')]
    [string] $Operation
)

$ErrorActionPreference = 'Stop'
if ($PSVersionTable.PSVersion.Major -lt 7) { exit 3 }

# The caller supplies bounded UTF-8 through stdin. There are no path or script arguments.
$utf8 = [Text.UTF8Encoding]::new($false, $true)
try {
    $reader = [IO.StreamReader]::new([Console]::OpenStandardInput(), $utf8, $false)
    try { $source = $reader.ReadToEnd() } finally { $reader.Dispose() }
    $byteCount = $utf8.GetByteCount($source)
    if ($byteCount -gt 512KB) { exit 2 }
    if ($source.StartsWith([string][char]0xFEFF, [StringComparison]::Ordinal)) {
        $source = $source.Substring(1)
    }
    switch ($Operation) {
        'text_stats' {
            $text = [IO.StringReader]::new($source)
            $lines = 0
            while ($null -ne $text.ReadLine()) { $lines++ }
            $text.Dispose()
            $result = '{"lines":' + $lines + ',"bytes":' + $byteCount + '}'
        }
        'format_json' {
            $document = [Text.Json.JsonDocument]::Parse($source, [Text.Json.JsonDocumentOptions]::new())
            try {
                $buffer = [IO.MemoryStream]::new()
                $options = [Text.Json.JsonWriterOptions]::new()
                $options.Indented = $true
                $options.Encoder = [Text.Encodings.Web.JavaScriptEncoder]::UnsafeRelaxedJsonEscaping
                $writer = [Text.Json.Utf8JsonWriter]::new($buffer, $options)
                try {
                    $document.RootElement.WriteTo($writer)
                    $writer.Flush()
                    if ($buffer.Length -gt 2MB) { exit 2 }
                    $result = $utf8.GetString($buffer.ToArray())
                } finally {
                    $writer.Dispose()
                    $buffer.Dispose()
                }
            } finally { $document.Dispose() }
        }
        'csv_stats' {
            $parser = [Microsoft.VisualBasic.FileIO.TextFieldParser]::new([IO.StringReader]::new($source))
            try {
                $parser.SetDelimiters(',')
                $parser.HasFieldsEnclosedInQuotes = $true
                $parser.TrimWhiteSpace = $false
                $headerColumns = 0
                if (!$parser.EndOfData) { $headerColumns = @($parser.ReadFields()).Count }
                $rows = 0
                $differentWidth = 0
                while (!$parser.EndOfData) {
                    $rows++
                    if (@($parser.ReadFields()).Count -ne $headerColumns) { $differentWidth++ }
                }
                $result = '{"data_rows":' + $rows + ',"header_columns":' + $headerColumns + ',"different_width_rows":' + $differentWidth + '}'
            } finally { $parser.Dispose() }
        }
    }
    $bytes = $utf8.GetBytes($result)
    if ($bytes.Length -gt 2MB) { exit 2 }
    $output = [Console]::OpenStandardOutput()
    $output.Write($bytes, 0, $bytes.Length)
    $output.Flush()
} catch {
    # Do not expose host paths, exceptions or source text in tool errors.
    exit 2
}
