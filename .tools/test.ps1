# Runs the test files at once, each against its own database, and prints short results.
$root = (Resolve-Path "$PSScriptRoot\..\backend").Path; $php = "$PSScriptRoot\php\php.exe"
@('PayTest,sak_test6', 'WorkflowTest,sak_test2', 'QuotationTest,sak_test8', 'SetupTest,sak_test9', 'PrivacyTest,sak_test3', 'VisitTest,sak_test5', 'PayrollTest,sak_test7', 'AccessTest,sak_test', 'NationalTest,sak_test4', 'TrainingTest,sak_test10', 'ClientCareTest,sak_test11', 'ReportTest,sak_test12', 'MarketingTest,sak_test13', 'HostingTest,sak_test14') | ForEach-Object -Parallel {
  $n, $db = $_ -split ','
  $psi = [Diagnostics.ProcessStartInfo]::new($using:php, "vendor\bin\phpunit --colors=never tests\Feature\$n.php")
  $psi.WorkingDirectory = $using:root; $psi.RedirectStandardOutput = $true; $psi.UseShellExecute = $false
  $psi.Environment['DB_DATABASE'] = $db; $psi.Environment['TEST_TOKEN'] = $n  # own database and own fake storage folder
  $p = [Diagnostics.Process]::Start($psi); $o = $p.StandardOutput.ReadToEnd(); $p.WaitForExit()
  try { $j = $o | ConvertFrom-Json; "$n $($j.result): $($j.passed)/$($j.tests) passed, $($j.assertions) assertions"
    @($j.failures) + @($j.error_details) | Where-Object { $_ } | ForEach-Object { "  - $(($_.test -split '::')[1]):$($_.line) $($_.message.Substring(0,[Math]::Min(520,$_.message.Length)))" }
  } catch { "$n exit $($p.ExitCode)"; $o.Substring(0, [Math]::Min(3000, $o.Length)) }
} -ThrottleLimit 4 # more than this at once fills the database lock table