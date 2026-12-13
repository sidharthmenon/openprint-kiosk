//! Windows spooler source: EnumPrintersW, OpenPrinterW, EnumJobsW and GetPrinterW (SRS 8.4).

use super::server::{PrinterQueue, QueueJob, QueueSource};
use super::OsPrinter;
use windows::core::{HSTRING, PCWSTR, PWSTR};
use windows::Win32::Graphics::Printing::{
    ClosePrinter, EnumJobsW, EnumPrintersW, GetDefaultPrinterW, GetPrinterW, OpenPrinterW, JOB_INFO_1W, PRINTER_ENUM_CONNECTIONS,
    PRINTER_ENUM_LOCAL, PRINTER_HANDLE, PRINTER_INFO_2W, PRINTER_INFO_6,
};
use windows::Win32::Storage::Xps::{DeviceCapabilitiesW, DC_COLORDEVICE, DC_DUPLEX};

/// First match in table order wins. PAUSED (0x1) is not a fault.
const JOB_FAULTS: [(u32, &str); 5] = [
    (0x40, "Printer is out of paper"),
    (0x20, "Printer is offline"),
    (0x200, "Print queue is blocked"),
    (0x400, "Printer needs attention"),
    (0x2, "Printer error"),
];
const PRINTER_FAULTS: [(u32, &str); 8] = [
    (0x8, "Paper jam"),
    (0x10, "Printer is out of paper"),
    (0x40000, "Out of ink or toner"),
    (0x400000, "Printer door is open"),
    (0x80, "Printer is offline"),
    (0x100000, "Printer needs attention"),
    (0x40, "Paper problem"),
    (0x2, "Printer error"),
];
const JOB_DONE: u32 = 0x80 | 0x1000;
const JOB_REMOVED: u32 = 0x4 | 0x100;

pub fn fault(bits: u32, table: &[(u32, &str)]) -> Option<String> {
    table.iter().find(|(bit, _)| bits & bit != 0).map(|(_, text)| text.to_string())
}

fn text(p: PWSTR) -> String {
    if p.is_null() {
        return String::new();
    }
    unsafe { p.to_string() }.unwrap_or_default()
}

/// Size-then-fill call pattern. The buffer is u64-backed so the structs inside are aligned;
/// slack covers jobs added between the two calls.
fn fill(mut call: impl FnMut(Option<&mut [u8]>, *mut u32) -> windows::core::Result<()>) -> Result<Vec<u64>, String> {
    let mut needed = 0u32;
    let _ = call(None, &mut needed);
    let mut buffer = vec![0u64; (needed as usize + 4096).div_ceil(8)];
    let bytes = unsafe { std::slice::from_raw_parts_mut(buffer.as_mut_ptr().cast::<u8>(), buffer.len() * 8) };
    call(Some(bytes), &mut needed).map_err(|e| e.message())?;
    Ok(buffer)
}

fn default_printer() -> Option<String> {
    let mut buffer = [0u16; 512];
    let mut len = buffer.len() as u32;
    let ok = unsafe { GetDefaultPrinterW(Some(PWSTR(buffer.as_mut_ptr())), &mut len) };
    ok.as_bool().then(|| text(PWSTR(buffer.as_mut_ptr())))
}

fn capability(name: &HSTRING, port: &HSTRING, which: windows::Win32::Storage::Xps::PRINTER_DEVICE_CAPABILITIES) -> Option<bool> {
    match unsafe { DeviceCapabilitiesW(name, port, which, None, None) } {
        -1 => None,
        n => Some(n == 1),
    }
}

pub struct WindowsSource;

impl QueueSource for WindowsSource {
    fn list(&self) -> Result<Vec<OsPrinter>, String> {
        let mut returned = 0u32;
        let buffer = fill(|b, needed| unsafe {
            EnumPrintersW(PRINTER_ENUM_LOCAL | PRINTER_ENUM_CONNECTIONS, PCWSTR::null(), 2, b, needed, &mut returned)
        })?;
        let infos = unsafe { std::slice::from_raw_parts(buffer.as_ptr().cast::<PRINTER_INFO_2W>(), returned as usize) };
        let default = default_printer();

        Ok(infos
            .iter()
            .map(|info| {
                let name = text(info.pPrinterName);
                let port = text(info.pPortName);
                let (h_name, h_port) = (HSTRING::from(name.as_str()), HSTRING::from(port.as_str()));
                OsPrinter {
                    is_default: default.as_deref() == Some(name.as_str()),
                    status: info.Status,
                    status_text: fault(info.Status, &PRINTER_FAULTS).unwrap_or_else(|| "ready".into()),
                    color: capability(&h_name, &h_port, DC_COLORDEVICE),
                    duplex: capability(&h_name, &h_port, DC_DUPLEX),
                    port: (!port.is_empty()).then_some(port),
                    name,
                }
            })
            .collect())
    }

    fn open(&self, printer: &str) -> Result<Box<dyn PrinterQueue>, String> {
        let mut handle = PRINTER_HANDLE::default();
        unsafe { OpenPrinterW(&HSTRING::from(printer), &mut handle, None) }.map_err(|e| e.message())?;
        Ok(Box::new(WindowsQueue { handle }))
    }
}

struct WindowsQueue {
    handle: PRINTER_HANDLE,
}

impl Drop for WindowsQueue {
    fn drop(&mut self) {
        let _ = unsafe { ClosePrinter(self.handle) };
    }
}

impl PrinterQueue for WindowsQueue {
    fn jobs(&mut self) -> Result<Vec<QueueJob>, String> {
        let mut returned = 0u32;
        let buffer = fill(|b, needed| unsafe { EnumJobsW(self.handle, 0, 256, 1, b, needed, &mut returned) })?;
        let jobs = unsafe { std::slice::from_raw_parts(buffer.as_ptr().cast::<JOB_INFO_1W>(), returned as usize) };
        Ok(jobs
            .iter()
            .map(|job| QueueJob {
                id: job.JobId,
                document: text(job.pDocument),
                done: job.Status & JOB_DONE != 0,
                removed: job.Status & JOB_REMOVED != 0,
                fault: fault(job.Status, &JOB_FAULTS),
                total_pages: job.TotalPages,
                pages_printed: job.PagesPrinted,
            })
            .collect())
    }

    fn printer_fault(&mut self) -> Option<String> {
        let buffer = fill(|b, needed| unsafe { GetPrinterW(self.handle, 6, b, needed) }).ok()?;
        let info = unsafe { &*buffer.as_ptr().cast::<PRINTER_INFO_6>() };
        fault(info.dwStatus, &PRINTER_FAULTS)
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn first_fault_in_table_order_wins() {
        assert_eq!(fault(0x2 | 0x40, &JOB_FAULTS).as_deref(), Some("Printer is out of paper"));
        assert_eq!(fault(0x1, &JOB_FAULTS), None);
        assert_eq!(fault(0x80 | 0x8, &PRINTER_FAULTS).as_deref(), Some("Paper jam"));
    }
}
