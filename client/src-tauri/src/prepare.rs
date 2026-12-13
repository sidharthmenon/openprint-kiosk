//! Document Preparer (SRS 7.9). Turns a PDF or image plus print settings into one ready-to-print
//! PDF with page range, copies, separators and duplex padding built in.
//!
//! It runs in a child process (`<agent exe> --prepare`) started with an empty environment and no
//! token, so a malicious or broken document can only crash that child.
//! ponytail: process isolation only; add AppContainer / sandbox-exec if the threat model needs it.

use image::codecs::jpeg::JpegEncoder;
use image::{DynamicImage, ImageDecoder, ImageReader, RgbImage};
use lopdf::{dictionary, Dictionary, Document, Object, ObjectId, Stream};
use serde::{Deserialize, Serialize};
use std::collections::HashMap;
use std::io::{Cursor, Read, Write};
use std::time::Duration;

const A4: (f32, f32) = (595.0, 842.0);
const IMAGE_MARGIN: f32 = 28.0;
const MAX_OUTPUT_PAGES: usize = 5000;

#[derive(Debug, Clone, Serialize, Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct Request {
    pub color: String,
    pub copies: u32,
    pub sides: String,
    pub page_range: Option<String>,
    pub duplex_capable: bool,
    /// Blank separator units before and after the document, set per shop (0 to 3).
    #[serde(default = "one")]
    pub separators_before: u32,
    #[serde(default = "one")]
    pub separators_after: u32,
}

/// The separator count when the server sends none: one unit before and after, as before shops could set it.
pub fn one() -> u32 {
    1
}

#[derive(Debug, Clone, Serialize, Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct Prepared {
    #[serde(skip)]
    pub pdf: Vec<u8>,
    /// Pages in the customer's file before the page range is applied.
    pub source_pages: u32,
    pub pages_per_copy: u32,
    pub total_pages: u32,
    pub mono: bool,
    pub duplex: bool,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Sheet {
    Blank,
    Page(u32),
}

/// SRS 7.9 step 4 grammar: `N`, `N-M`, `N-`, comma separated, 1-based, spaces ignored.
pub fn select_pages(range: Option<&str>, page_count: u32) -> Option<Vec<u32>> {
    let range: String = range.unwrap_or("").chars().filter(|c| !c.is_whitespace()).collect();
    if range.is_empty() {
        return Some((1..=page_count).collect());
    }
    let mut pages = std::collections::BTreeSet::new();
    for item in range.split(',') {
        let (from, to, open_ended) = match item.split_once('-') {
            Some((a, "")) => (a.parse::<u32>().ok()?, page_count, true),
            Some((a, b)) => (a.parse::<u32>().ok()?, b.parse::<u32>().ok()?, false),
            None => {
                let n = item.parse::<u32>().ok()?;
                (n, n, false)
            }
        };
        if from < 1 || (!open_ended && to < from) {
            return None;
        }
        pages.extend(from..=to.min(page_count));
    }
    (!pages.is_empty()).then(|| pages.into_iter().collect())
}

/// SRS 7.9 step 5 and AT-05/AT-06. Duplex separators are whole blank sheets and every copy
/// starts on the front of a sheet.
pub fn layout(selected: &[u32], copies: u32, duplex: bool, lead: u32, trail: u32) -> Vec<Sheet> {
    let unit = if duplex { 2 } else { 1 };
    let mut sheets = vec![Sheet::Blank; (lead * unit) as usize];
    for copy in 0..copies {
        sheets.extend(selected.iter().map(|p| Sheet::Page(*p)));
        let more_follows = copy + 1 < copies || trail > 0;
        if duplex && selected.len() % 2 == 1 && more_follows {
            sheets.push(Sheet::Blank);
        }
    }
    sheets.extend(std::iter::repeat_n(Sheet::Blank, (trail * unit) as usize));
    sheets
}

pub fn prepare(bytes: &[u8], request: &Request) -> Result<Prepared, String> {
    let duplex = request.sides == "double";
    if duplex && !request.duplex_capable {
        return Err("printer cannot print double-sided".into());
    }
    let doc = match bytes {
        [b'%', b'P', b'D', b'F', ..] => open_pdf(bytes)?,
        [0xFF, 0xD8, 0xFF, ..] | [0x89, b'P', b'N', b'G', ..] => image_document(bytes)?,
        _ => return Err("unsupported file type".into()),
    };
    let page_count = doc.get_pages().len() as u32;
    if page_count == 0 {
        return Err("document has no pages".into());
    }
    let selected = select_pages(request.page_range.as_deref(), page_count).ok_or("page range selects no pages")?;
    // The counts come from the server; never more than the 3 the admin form allows.
    let (lead, trail) = (request.separators_before.min(3), request.separators_after.min(3));
    let sheets = layout(&selected, request.copies.max(1), duplex, lead, trail);
    if sheets.len() > MAX_OUTPUT_PAGES {
        return Err("document too large to prepare".into());
    }
    Ok(Prepared {
        pdf: build(doc, &sheets)?,
        source_pages: page_count,
        pages_per_copy: selected.len() as u32,
        total_pages: sheets.len() as u32,
        mono: request.color == "bw",
        duplex,
    })
}

fn open_pdf(bytes: &[u8]) -> Result<Document, String> {
    let doc = Document::load_mem(bytes).map_err(|_| {
        let encrypted = bytes.windows(8).any(|w| w == b"/Encrypt");
        if encrypted { "document is password-protected" } else { "document is damaged" }.to_string()
    })?;
    // lopdf opens empty-password files itself; anything still encrypted needs a password.
    if doc.is_encrypted() {
        return Err("document is password-protected".into());
    }
    Ok(doc)
}

/// SRS 7.9 step 2: one A4 page, landscape when wider than tall, fitted inside 28 pt margins.
fn image_document(bytes: &[u8]) -> Result<Document, String> {
    fn damaged<E>(_: E) -> String {
        "image is damaged".into()
    }
    let mut decoder = ImageReader::new(Cursor::new(bytes)).with_guessed_format().map_err(damaged)?.into_decoder().map_err(damaged)?;
    let orientation = decoder.orientation().unwrap_or(image::metadata::Orientation::NoTransforms);
    let mut img = DynamicImage::from_decoder(decoder).map_err(damaged)?;
    img.apply_orientation(orientation);
    // 300 dpi on A4 is about 3508 px on the long side; more only bloats the spool file.
    if img.width().max(img.height()) > 3508 {
        img = img.resize(3508, 3508, image::imageops::FilterType::Triangle);
    }
    let rgb = flatten_on_white(img);
    let (w, h) = rgb.dimensions();
    let mut jpeg = Vec::new();
    JpegEncoder::new_with_quality(&mut jpeg, 90).encode_image(&rgb).map_err(|e| e.to_string())?;

    let (pw, ph) = if w > h { (A4.1, A4.0) } else { A4 };
    let scale = ((pw - 2.0 * IMAGE_MARGIN) / w as f32).min((ph - 2.0 * IMAGE_MARGIN) / h as f32);
    let (dw, dh) = (w as f32 * scale, h as f32 * scale);
    let (x, y) = ((pw - dw) / 2.0, (ph - dh) / 2.0);

    let mut doc = Document::with_version("1.5");
    let pages_id = doc.new_object_id();
    let image_id = doc.add_object(Stream::new(
        dictionary! { "Type" => "XObject", "Subtype" => "Image", "Width" => w as i64, "Height" => h as i64,
            "ColorSpace" => "DeviceRGB", "BitsPerComponent" => 8, "Filter" => "DCTDecode" },
        jpeg,
    ));
    let content = format!("q {dw:.2} 0 0 {dh:.2} {x:.2} {y:.2} cm /Im0 Do Q");
    let content_id = doc.add_object(Stream::new(dictionary! {}, content.into_bytes()));
    let page_id = doc.add_object(dictionary! {
        "Type" => "Page", "Parent" => pages_id, "Contents" => content_id,
        "MediaBox" => vec![0.into(), 0.into(), pw.into(), ph.into()],
        "Resources" => dictionary! { "XObject" => dictionary! { "Im0" => image_id } },
    });
    doc.objects.insert(pages_id, Object::Dictionary(dictionary! { "Type" => "Pages", "Kids" => vec![page_id.into()], "Count" => 1 }));
    let catalog_id = doc.add_object(dictionary! { "Type" => "Catalog", "Pages" => pages_id });
    doc.trailer.set("Root", catalog_id);
    Ok(doc)
}

fn flatten_on_white(img: DynamicImage) -> RgbImage {
    if !img.color().has_alpha() {
        return img.to_rgb8();
    }
    let rgba = img.to_rgba8();
    RgbImage::from_fn(rgba.width(), rgba.height(), |x, y| {
        let [r, g, b, a] = rgba.get_pixel(x, y).0;
        let blend = |c: u8| ((c as u32 * a as u32 + 255 * (255 - a as u32)) / 255) as u8;
        image::Rgb([blend(r), blend(g), blend(b)])
    })
}

/// A standalone copy of a page dictionary: inherited attributes are copied down so the page
/// can hang off a new page tree. Content streams and resources are shared, not duplicated.
fn page_template(doc: &Document, id: ObjectId) -> Result<Dictionary, String> {
    let damaged = |_| "document is damaged".to_string();
    let mut page = doc.get_dictionary(id).map_err(damaged)?.clone();
    let mut parent = page.get(b"Parent").and_then(Object::as_reference).ok();
    for _ in 0..64 {
        let Some(parent_id) = parent else { break };
        let node = doc.get_dictionary(parent_id).map_err(damaged)?;
        for key in [&b"Resources"[..], b"MediaBox", b"CropBox", b"Rotate"] {
            if !page.has(key)
                && let Ok(value) = node.get(key)
            {
                page.set(key.to_vec(), value.clone());
            }
        }
        parent = node.get(b"Parent").and_then(Object::as_reference).ok();
    }
    if !page.has(b"MediaBox") {
        page.set("MediaBox", vec![0.into(), 0.into(), A4.0.into(), A4.1.into()]);
    }
    Ok(page)
}

fn build(mut doc: Document, sheets: &[Sheet]) -> Result<Vec<u8>, String> {
    let pages = doc.get_pages();
    let mut templates: HashMap<u32, Dictionary> = HashMap::new();
    for sheet in sheets {
        if let Sheet::Page(n) = sheet
            && !templates.contains_key(n)
        {
            templates.insert(*n, page_template(&doc, pages[n])?);
        }
    }
    let first = sheets.iter().find_map(|s| if let Sheet::Page(n) = s { Some(*n) } else { None }).ok_or("page range selects no pages")?;
    let media_box = templates[&first].get(b"MediaBox").ok().and_then(|o| doc.dereference(o).ok()).map(|(_, o)| o.clone());
    let blank = dictionary! {
        "Type" => "Page",
        "MediaBox" => media_box.unwrap_or_else(|| vec![0.into(), 0.into(), A4.0.into(), A4.1.into()].into()),
        "Resources" => dictionary! {},
    };

    let pages_id = doc.new_object_id();
    let kids: Vec<Object> = sheets
        .iter()
        .map(|sheet| {
            let mut page = match sheet {
                Sheet::Page(n) => templates[n].clone(),
                Sheet::Blank => blank.clone(),
            };
            page.set("Parent", pages_id);
            doc.add_object(page).into()
        })
        .collect();
    let count = kids.len() as i64;
    doc.objects.insert(pages_id, Object::Dictionary(dictionary! { "Type" => "Pages", "Kids" => kids, "Count" => count }));

    let catalog = doc.catalog_mut().map_err(|_| "document is damaged".to_string())?;
    catalog.set("Pages", pages_id);
    // No scripts, auto-actions or outlines pointing at the old page tree.
    for key in [&b"OpenAction"[..], b"AA", b"Outlines", b"PageLabels"] {
        catalog.remove(key);
    }
    doc.prune_objects();

    let mut out = Vec::new();
    doc.save_to(&mut out).map_err(|_| "document is damaged".to_string())?;
    Ok(out)
}

/// Entry point of the `--prepare` child: stdin = JSON request line + document bytes,
/// stdout = JSON answer line + PDF bytes.
pub fn child_main() -> ! {
    let mut input = Vec::new();
    let result = std::io::stdin()
        .read_to_end(&mut input)
        .map_err(|e| e.to_string())
        .and_then(|_| {
            let split = input.iter().position(|b| *b == b'\n').ok_or("bad request")?;
            let request: Request = serde_json::from_slice(&input[..split]).map_err(|e| e.to_string())?;
            prepare(&input[split + 1..], &request)
        });

    let mut out = std::io::stdout().lock();
    let _ = match result {
        Ok(prepared) => {
            let mut header = serde_json::to_value(&prepared).unwrap_or_default();
            header["ok"] = true.into();
            writeln!(out, "{header}").and_then(|_| out.write_all(&prepared.pdf))
        }
        Err(error) => writeln!(out, "{}", serde_json::json!({ "ok": false, "error": error })),
    };
    let _ = out.flush();
    std::process::exit(0);
}

/// Runs the preparer in its own process with no environment, killed after 30 s (PRE-03).
pub async fn prepare_isolated(exe: &std::path::Path, bytes: &[u8], request: &Request) -> Result<Prepared, String> {
    use tokio::io::{AsyncReadExt, AsyncWriteExt};
    let mut command = tokio::process::Command::new(exe);
    command.arg("--prepare").env_clear().stdin(std::process::Stdio::piped()).stdout(std::process::Stdio::piped()).stderr(std::process::Stdio::null()).kill_on_drop(true);
    #[cfg(windows)]
    {
        if let Ok(root) = std::env::var("SystemRoot") {
            command.env("SystemRoot", root);
        }
        command.creation_flags(0x0800_0000); // CREATE_NO_WINDOW
    }
    let mut child = command.spawn().map_err(|e| format!("could not start the document preparer: {e}"))?;
    let mut stdin = child.stdin.take().expect("piped stdin");
    let mut stdout = child.stdout.take().expect("piped stdout");
    let mut header = serde_json::to_vec(request).map_err(|e| e.to_string())?;
    header.push(b'\n');

    let run = async {
        let write = async {
            let _ = stdin.write_all(&header).await;
            let _ = stdin.write_all(bytes).await;
            drop(stdin);
        };
        let mut output = Vec::new();
        let (_, read) = tokio::join!(write, stdout.read_to_end(&mut output));
        read.map(|_| output)
    };
    let output = match tokio::time::timeout(Duration::from_secs(30), run).await {
        Ok(Ok(output)) => output,
        Ok(Err(e)) => return Err(e.to_string()),
        Err(_) => {
            let _ = child.kill().await;
            return Err("document too large to prepare".into());
        }
    };
    let _ = child.wait().await;

    let split = output.iter().position(|b| *b == b'\n').ok_or("document is damaged")?;
    let header: serde_json::Value = serde_json::from_slice(&output[..split]).map_err(|_| "document is damaged")?;
    if header["ok"] != true {
        return Err(header["error"].as_str().unwrap_or("document is damaged").to_string());
    }
    let mut prepared: Prepared = serde_json::from_value(header).map_err(|_| "document is damaged")?;
    prepared.pdf = output[split + 1..].to_vec();
    Ok(prepared)
}

#[cfg(test)]
mod tests {
    use super::*;
    use Sheet::{Blank as B, Page as P};

    #[test]
    fn range_grammar() {
        assert_eq!(select_pages(None, 3), Some(vec![1, 2, 3]));
        assert_eq!(select_pages(Some(" 2-4, 9 ,3"), 10), Some(vec![2, 3, 4, 9]));
        assert_eq!(select_pages(Some("8-"), 10), Some(vec![8, 9, 10]));
        assert_eq!(select_pages(Some("5-20"), 10), Some(vec![5, 6, 7, 8, 9, 10]));
        assert_eq!(select_pages(Some("11"), 10), None);
        assert_eq!(select_pages(Some("0"), 10), None);
        assert_eq!(select_pages(Some("4-2"), 10), None);
        assert_eq!(select_pages(Some("a"), 10), None);
    }

    #[test]
    fn at05_range_and_copies() {
        let sheets = layout(&[2, 3, 4, 9], 2, false, 1, 1);
        assert_eq!(sheets, vec![B, P(2), P(3), P(4), P(9), P(2), P(3), P(4), P(9), B]);
    }

    #[test]
    fn at06_duplex_padding() {
        let sheets = layout(&[1, 2, 3], 2, true, 1, 1);
        assert_eq!(sheets, vec![B, B, P(1), P(2), P(3), B, P(1), P(2), P(3), B, B, B]);
        assert_eq!(sheets.len() % 2, 0, "whole sheets");
    }

    fn request(range: Option<&str>, copies: u32) -> Request {
        Request {
            color: "bw".into(),
            copies,
            sides: "single".into(),
            page_range: range.map(String::from),
            duplex_capable: false,
            separators_before: 1,
            separators_after: 1,
        }
    }

    fn sample_pdf(pages: u32) -> Vec<u8> {
        let mut doc = Document::with_version("1.5");
        let pages_id = doc.new_object_id();
        let kids: Vec<Object> = (0..pages)
            .map(|i| {
                let content = doc.add_object(Stream::new(dictionary! {}, format!("% page {}", i + 1).into_bytes()));
                doc.add_object(dictionary! { "Type" => "Page", "Parent" => pages_id, "Contents" => content }).into()
            })
            .collect();
        doc.objects.insert(
            pages_id,
            Object::Dictionary(dictionary! { "Type" => "Pages", "Kids" => kids, "Count" => pages as i64,
                "MediaBox" => vec![0.into(), 0.into(), 612.into(), 792.into()] }),
        );
        let catalog = doc.add_object(dictionary! { "Type" => "Catalog", "Pages" => pages_id });
        doc.trailer.set("Root", catalog);
        let mut out = Vec::new();
        doc.save_to(&mut out).unwrap();
        out
    }

    #[test]
    fn builds_the_planned_pdf_with_inherited_media_box() {
        let prepared = prepare(&sample_pdf(10), &request(Some("2-4,9"), 2)).unwrap();
        assert_eq!((prepared.pages_per_copy, prepared.total_pages, prepared.mono), (4, 10, true));
        assert_eq!(prepared.source_pages, 10);
        let doc = Document::load_mem(&prepared.pdf).unwrap();
        let pages = doc.get_pages();
        assert_eq!(pages.len(), 10);
        let second = doc.get_dictionary(pages[&2]).unwrap();
        assert!(second.has(b"MediaBox"), "inherited MediaBox copied down");
        let blank = doc.get_dictionary(pages[&1]).unwrap();
        assert!(!blank.has(b"Contents"));
    }

    #[test]
    fn shop_separator_counts_shape_the_output() {
        let blank_pages = |prepared: &Prepared| {
            let doc = Document::load_mem(&prepared.pdf).unwrap();
            doc.get_pages().values().map(|id| !doc.get_dictionary(*id).unwrap().has(b"Contents")).collect::<Vec<_>>()
        };
        let mut none = request(None, 1);
        (none.separators_before, none.separators_after) = (0, 0);
        assert_eq!(blank_pages(&prepare(&sample_pdf(2), &none).unwrap()), [false, false]);

        let mut more = request(None, 1);
        (more.separators_before, more.separators_after) = (2, 1);
        assert_eq!(blank_pages(&prepare(&sample_pdf(2), &more).unwrap()), [true, true, false, false, true]);

        let mut too_many = request(None, 1);
        too_many.separators_before = 50;
        assert_eq!(prepare(&sample_pdf(1), &too_many).unwrap().total_pages, 3 + 1 + 1, "capped at 3");
    }

    #[test]
    fn at09_unsupported_and_damaged_files() {
        assert_eq!(prepare(b"PK\x03\x04 docx", &request(None, 1)).unwrap_err(), "unsupported file type");
        assert_eq!(prepare(b"%PDF-1.7 garbage", &request(None, 1)).unwrap_err(), "document is damaged");
        let mut double = request(None, 1);
        double.sides = "double".into();
        assert_eq!(prepare(&sample_pdf(1), &double).unwrap_err(), "printer cannot print double-sided");
    }

    #[test]
    fn at08_landscape_image_becomes_landscape_a4() {
        let mut png = Vec::new();
        DynamicImage::new_rgba8(400, 200).write_to(&mut Cursor::new(&mut png), image::ImageFormat::Png).unwrap();
        let prepared = prepare(&png, &request(None, 1)).unwrap();
        let doc = Document::load_mem(&prepared.pdf).unwrap();
        let pages = doc.get_pages();
        let content_page = doc.get_dictionary(pages[&2]).unwrap();
        let media_box = content_page.get(b"MediaBox").unwrap().as_array().unwrap();
        assert_eq!(media_box[2].as_float().unwrap(), 842.0);
    }
}
