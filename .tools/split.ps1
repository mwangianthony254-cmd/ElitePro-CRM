param([string]$Bundle, [string]$Base)
# Writes each "=== relative/path" section of a bundle to its own file.
$root = (Get-Location).Path
foreach ($part in [regex]::Split($Bundle.Replace("`r",''), '(?m)^=== ') | Where-Object { $_.Trim() }) {
  $i = $part.IndexOf("`n"); $file = [IO.Path]::Combine($root, $Base, $part.Substring(0,$i).Trim())
  [IO.Directory]::CreateDirectory([IO.Path]::GetDirectoryName($file)) | Out-Null
  [IO.File]::WriteAllText($file, $part.Substring($i+1).Trim("`n") + "`n")
}