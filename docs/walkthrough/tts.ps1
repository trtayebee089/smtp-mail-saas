param([string]$Dir)
# Offline narration with the Windows OneCore voices (WinRT), falling back to System.Speech.
$ErrorActionPreference = 'Stop'
$json = Get-Content -Raw -Encoding UTF8 (Join-Path $Dir 'narration.json') | ConvertFrom-Json
$out = Join-Path $Dir 'voice'
New-Item -ItemType Directory -Force $out | Out-Null

Add-Type -AssemblyName System.Runtime.WindowsRuntime
$null = [Windows.Media.SpeechSynthesis.SpeechSynthesizer, Windows.Media.SpeechSynthesis, ContentType = WindowsRuntime]
$null = [Windows.Storage.Streams.DataReader, Windows.Storage.Streams, ContentType = WindowsRuntime]
$asTask = ([System.WindowsRuntimeSystemExtensions].GetMethods() | Where-Object { $_.Name -eq 'AsTask' -and $_.GetParameters().Count -eq 1 -and $_.GetParameters()[0].ParameterType.Name -eq 'IAsyncOperation`1' })[0]
function Await($op, [Type]$t) { $task = $asTask.MakeGenericMethod($t).Invoke($null, @($op)); $task.Wait(-1) | Out-Null; $task.Result }

$synth = New-Object Windows.Media.SpeechSynthesis.SpeechSynthesizer
$voice = [Windows.Media.SpeechSynthesis.SpeechSynthesizer]::AllVoices | Where-Object { $_.DisplayName -like '*Aria*' -or $_.DisplayName -like '*Mark*' } | Select-Object -First 1
if ($voice) { $synth.Voice = $voice }
Write-Output ("voice: " + $synth.Voice.DisplayName)
$synth.Options.SpeakingRate = 0.9  # a little slower, easier to follow

foreach ($p in $json.PSObject.Properties) {
  $stream = Await ($synth.SynthesizeTextToStreamAsync($p.Value)) ([Windows.Media.SpeechSynthesis.SpeechSynthesisStream])
  $reader = New-Object Windows.Storage.Streams.DataReader($stream.GetInputStreamAt(0))
  $n = [uint32]$stream.Size
  Await ($reader.LoadAsync($n)) ([uint32]) | Out-Null
  $bytes = New-Object byte[] $n
  $reader.ReadBytes($bytes)
  [IO.File]::WriteAllBytes((Join-Path $out ($p.Name + '.wav')), $bytes)
}
Write-Output 'ok'
