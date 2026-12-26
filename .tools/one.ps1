# Runs one test file: .\.tools\one.ps1 PayTest sak_test6
param($name, $db, $filter = '')
$o = cmd /c "cd `"$PSScriptRoot\..\backend`" && set DB_DATABASE=$db&& ..\.tools\php\php.exe vendor\bin\phpunit --colors=never tests\Feature\$name.php $(if($filter){"--filter $filter"})"
try { $j = $o | ConvertFrom-Json; "$name $($j.result): $($j.passed)/$($j.tests) passed, $($j.assertions) assertions"
  @($j.failures) + @($j.error_details) | Where-Object { $_ } | ForEach-Object { $m = $_.message; "  - $(($_.test -split '::')[1]):$($_.line) $($m.Substring(0,[Math]::Min(420,$m.Length)))"; ($m -split "`n" | Where-Object { $_ -match '^#\d+ .*\\(app|routes|database)\\' } | Select-Object -First 3) -replace '.*\\backend\\','      ' }
} catch { ("$o").Substring(0, [Math]::Min(3000, "$o".Length)) }
