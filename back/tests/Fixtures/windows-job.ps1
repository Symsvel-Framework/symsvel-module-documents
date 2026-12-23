# CI only: qualify Windows job limits on a disposable PHP process.
$ErrorActionPreference = 'Stop'
if (-not [Environment]::Is64BitProcess -or $env:RUNNER_OS -ne 'Windows') { throw 'Windows x64' }
Add-Type -TypeDefinition @'
using System;
using System.Runtime.InteropServices;
using System.ComponentModel;

public sealed class ImageJobProbe : IDisposable {
    [StructLayout(LayoutKind.Sequential)]
    struct Basic {
        public long ProcessTime, JobTime;
        public uint Flags;
        public UIntPtr MinWorking, MaxWorking;
        public uint ActiveProcesses;
        public UIntPtr Affinity;
        public uint Priority, Scheduling;
    }
    [StructLayout(LayoutKind.Sequential)]
    struct Limits {
        public Basic Basic;
        public ulong ReadOps, WriteOps, OtherOps, ReadBytes, WriteBytes, OtherBytes;
        public UIntPtr ProcessMemory, JobMemory, PeakProcessMemory, PeakJobMemory;
    }
    [DllImport("kernel32.dll", SetLastError=true)]
    static extern IntPtr CreateJobObjectW(IntPtr attributes, IntPtr name);
    [DllImport("kernel32.dll", SetLastError=true)]
    static extern bool SetInformationJobObject(IntPtr job, int type, ref Limits info, int size);
    [DllImport("kernel32.dll", SetLastError=true)]
    static extern bool QueryInformationJobObject(IntPtr job, int type, out Limits info, int size, IntPtr written);
    [DllImport("kernel32.dll", SetLastError=true)]
    static extern bool AssignProcessToJobObject(IntPtr job, IntPtr process);
    [DllImport("kernel32.dll")]
    static extern bool CloseHandle(IntPtr handle);

    IntPtr job;
    public ImageJobProbe(IntPtr process) {
        const uint cpu = 2, memory = 0x100, killOnClose = 0x2000;
        var limits = new Limits();
        limits.Basic.Flags = cpu | memory | killOnClose;
        limits.Basic.ProcessTime = 10000000;
        limits.ProcessMemory = new UIntPtr(128u * 1024u * 1024u);
        int size = Marshal.SizeOf(typeof(Limits));
        job = CreateJobObjectW(IntPtr.Zero, IntPtr.Zero);
        if (job == IntPtr.Zero) throw new Win32Exception();
        try {
            Limits actual;
            if (!SetInformationJobObject(job, 9, ref limits, size)
                || !QueryInformationJobObject(job, 9, out actual, size, IntPtr.Zero)
                || !AssignProcessToJobObject(job,process)) throw new Win32Exception();
            if ((actual.Basic.Flags & limits.Basic.Flags) != limits.Basic.Flags
                || actual.Basic.ProcessTime != limits.Basic.ProcessTime
                || actual.ProcessMemory != limits.ProcessMemory) throw new InvalidOperationException();
        } catch { Dispose(); throw; }
    }
    public void Dispose() {
        if (job != IntPtr.Zero) { CloseHandle(job); job = IntPtr.Zero; }
    }
}
'@
foreach ($mode in 'normal','memory','cpu','close') {
    $psi = [Diagnostics.ProcessStartInfo]::new()
    $psi.FileName = (Get-Command php.exe).Source
    $psi.UseShellExecute = $false
    $psi.RedirectStandardInput = $true
    $psi.RedirectStandardOutput = $true
    $psi.RedirectStandardError = $true
    foreach ($arg in '-n','-d','memory_limit=-1','-d','display_errors=stderr',"$PSScriptRoot/windows-job.php",$mode) {
        $psi.ArgumentList.Add($arg)
    }
    $p = [Diagnostics.Process]::Start($psi)
    $job = $null
    try {
        $job = [ImageJobProbe]::new($p.Handle)
        $p.StandardInput.WriteLine('START')
        $p.StandardInput.Close()
        $ready = $p.StandardOutput.ReadLineAsync()
        if (-not $ready.Wait(5000) -or $ready.Result -ne 'READY') { throw "$mode READY" }
        if ($mode -eq 'close') { $job.Dispose() }
        if (-not $p.WaitForExit(10000)) { throw "$mode timeout" }
        $output = $p.StandardOutput.ReadToEnd()
        $errors = $p.StandardError.ReadToEnd()
        Write-Output "$mode exit=$($p.ExitCode) cpu=$($p.TotalProcessorTime.TotalSeconds)"
        if ($mode -eq 'normal') {
            if ($p.ExitCode -ne 0 -or $output.Trim() -ne 'OK') { throw $errors }
        } elseif ($output -ne '' -or $p.ExitCode -eq 88) { throw "$mode overflow" }
        if ($mode -eq 'memory' -and ($p.ExitCode -eq 0 -or $errors -notmatch 'memory|allocat')) { throw $errors }
        if ($mode -eq 'cpu' -and $p.UserProcessorTime.TotalSeconds -lt 0.8) { throw 'CPU' }
    } finally {
        if ($null -ne $job) { $job.Dispose() }
        if (-not $p.HasExited) { $p.Kill() }
        $p.Dispose()
    }
}
