// Prevents an additional console window on Windows in release, DO NOT REMOVE!!
#![cfg_attr(not(debug_assertions), windows_subsystem = "windows")]

/// One executable, three roles: the agent, the Spool Monitor child, the document preparer child.
fn main() {
    match std::env::args().nth(1).as_deref() {
        Some("--spool-monitor") => print_agent_lib::monitor::server::run(),
        Some("--prepare") => print_agent_lib::prepare::child_main(),
        _ => print_agent_lib::run(),
    }
}
