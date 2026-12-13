//! Print Agent: pairs with the shop server, prints paid documents unattended, reports progress.

pub mod api;
pub mod bridge;
pub mod config;
pub mod core;
pub mod dispatch;
pub mod ledger;
pub mod monitor;
pub mod poller;
pub mod prepare;
pub mod printers;
pub mod realtime;
pub mod state;

use crate::config::Config;
use crate::core::Core;
use std::sync::Arc;
use std::time::Duration;
use tauri::menu::{Menu, MenuItem};
use tauri::tray::{MouseButton, MouseButtonState, TrayIconBuilder, TrayIconEvent};
use tauri::{AppHandle, Manager, WindowEvent};
use tauri_plugin_log::{RotationStrategy, Target, TargetKind};

fn show(app: &AppHandle) {
    if let Some(window) = app.get_webview_window("main") {
        let _ = window.show();
        let _ = window.unminimize();
        let _ = window.set_focus();
    }
}

fn build_tray(app: &tauri::App) -> tauri::Result<()> {
    let open = MenuItem::with_id(app, "open", "Open", true, None::<&str>)?;
    let quit = MenuItem::with_id(app, "quit", "Quit (stops printing)", true, None::<&str>)?;
    let menu = Menu::with_items(app, &[&open, &quit])?;
    let mut tray = TrayIconBuilder::with_id("main").tooltip("Print service running").menu(&menu).show_menu_on_left_click(false);
    if let Some(icon) = app.default_window_icon() {
        tray = tray.icon(icon.clone());
    }
    tray.on_menu_event(|app, event| match event.id.as_ref() {
        "open" => show(app),
        "quit" => app.exit(0),
        _ => {}
    })
    .on_tray_icon_event(|tray, event| {
        if let TrayIconEvent::Click { button: MouseButton::Left, button_state: MouseButtonState::Up, .. } = event {
            show(tray.app_handle());
        }
    })
    .build(app)?;
    Ok(())
}

/// Monitor ping every minute (MON-05); spool temp sweep every hour (SRS 7.14).
async fn housekeeping(core: Arc<Core>) {
    let mut minutes = tokio::time::interval(Duration::from_secs(60));
    for minute in 0u64.. {
        minutes.tick().await;
        core.monitor.ping().await;
        if minute % 60 == 0 {
            dispatch::sweep_spool_dir();
        }
    }
}

pub fn run() {
    // A panic in a task is logged and contained; it never closes the agent.
    std::panic::set_hook(Box::new(|info| log::error!("panic: {info}")));

    tauri::Builder::default()
        .plugin(tauri_plugin_single_instance::init(|app, _args, _cwd| show(app)))
        .plugin(
            tauri_plugin_log::Builder::new()
                .targets([Target::new(TargetKind::LogDir { file_name: None }), Target::new(TargetKind::Stdout)])
                .max_file_size(5_000_000)
                .rotation_strategy(RotationStrategy::KeepSome(5))
                .level(log::LevelFilter::Info)
                .build(),
        )
        .plugin(tauri_plugin_autostart::init(tauri_plugin_autostart::MacosLauncher::LaunchAgent, None))
        .plugin(tauri_plugin_notification::init())
        .plugin(tauri_plugin_opener::init())
        .setup(|app| {
            if !cfg!(debug_assertions) {
                use tauri_plugin_autostart::ManagerExt;
                if let Err(e) = app.autolaunch().enable() {
                    log::warn!("could not enable start at login: {e}");
                }
            }
            let data_dir = app.path().app_data_dir()?;
            std::fs::create_dir_all(&data_dir)?;
            let core = Core::new(app.handle().clone(), Config::load(data_dir));
            log::info!("print agent {} using {}", api::VERSION, core.cfg.server);
            app.manage(core.clone());
            build_tray(app)?;
            tauri::async_runtime::spawn(housekeeping(core.clone()));
            if core.shop().is_some() {
                core.start_session();
            }
            Ok(())
        })
        .on_window_event(|window, event| {
            // Closing the window keeps the agent printing in the tray.
            if let WindowEvent::CloseRequested { api, .. } = event {
                api.prevent_close();
                let _ = window.hide();
            }
        })
        .invoke_handler(tauri::generate_handler![
            bridge::get_app_info,
            bridge::pair,
            bridge::sign_out,
            bridge::api,
            bridge::rescan_printers,
            bridge::retry_document,
            bridge::get_ledger,
            bridge::open_external,
            bridge::open_logs_folder,
            bridge::open_settings_folder,
        ])
        .run(tauri::generate_context!())
        .expect("error while running the print agent");
}
