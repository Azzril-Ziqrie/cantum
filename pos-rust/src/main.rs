use std::env;

use cantum_pos::client::PosClient;
use cantum_pos::models::*;
use cantum_pos::receipt::{PaperWidth, build_escpos, render_text};

fn main() {
    let args: Vec<String> = env::args().collect();
    let cmd = args.get(1).map(String::as_str).unwrap_or("help");

    match cmd {
        "demo-receipt" => {
            let width = match args.get(2).map(String::as_str) {
                Some("80") => PaperWidth::Mm80,
                _ => PaperWidth::Mm58,
            };
            println!("{}", render_text(&sample_receipt(), width));
        }
        "demo-escpos" => {
            let bytes = build_escpos(&sample_receipt(), PaperWidth::Mm58);
            println!("ESC/POS payload siap kirim: {} bytes (header={:02X?}, tail={:02X?})",
                bytes.len(),
                &bytes[..2],
                &bytes[bytes.len() - 4..],
            );
        }
        "bootstrap" => {
            let base = args.get(2).map(String::as_str).unwrap_or("http://127.0.0.1:8081");
            let branch = args.get(3).and_then(|s| s.parse::<u64>().ok());
            let token = env::var("ONEPAY_POS_TOKEN").ok();
            let client = PosClient::new(base, token).expect("Gagal inisialisasi PosClient");
            match client.bootstrap(branch) {
                Ok(data) => println!(
                    "Cabang: {} | Menu: {} | Meja: {} | Metode bayar: {}",
                    data.branch.name,
                    data.menu.len(),
                    data.tables.len(),
                    data.payment_methods.len(),
                ),
                Err(err) => {
                    eprintln!("Gagal bootstrap POS: {err}");
                    std::process::exit(1);
                }
            }
        }
        _ => {
            println!("Cantum OnePay — Rust POS Client & ESC/POS Engine");
            println!("Pemakaian:");
            println!("  cantum-pos demo-receipt [58|80]         Pratinjau struk thermal");
            println!("  cantum-pos demo-escpos                  Uji generator byte ESC/POS");
            println!("  cantum-pos bootstrap <url> [branch_id]  Cek koneksi ke Laravel POS API");
        }
    }
}

fn sample_receipt() -> ReceiptResponse {
    ReceiptResponse {
        brand: ReceiptBrand {
            name: "Cantum Kopi".into(),
            tagline: Some("Dine-in & Takeaway".into()),
        },
        branch: ReceiptBranch {
            id: 1,
            name: "Cabang Kemang".into(),
            address: Some("Jl. Kemang No. 10".into()),
        },
        order: ReceiptOrder {
            code: "OP261231DEMO0001".into(),
            order_type: "takeaway".into(),
            source: "pos".into(),
            table_label: "Takeaway".into(),
            customer_name: Some("Satjan Lingga".into()),
            cashier_name: Some("Cut Mutia".into()),
            status: "paid".into(),
            created_at: None,
            paid_at: None,
        },
        lines: vec![
            ReceiptLine {
                name: "Es Kopi Susu".into(),
                qty: 2,
                unit_price: 25000,
                line_total: 50000,
                modifiers: vec!["Besar".into()],
                note: Some("Es sedikit".into()),
            },
            ReceiptLine {
                name: "Nasi Goreng".into(),
                qty: 1,
                unit_price: 30000,
                line_total: 30000,
                modifiers: vec![],
                note: None,
            },
        ],
        totals: ReceiptTotals {
            subtotal: 80000,
            discount: 0,
            discount_label: None,
            service: 4000,
            tax: 8400,
            rounding: 0,
            total: 92400,
        },
        payment: ReceiptPayment {
            method: "cash".into(),
            method_label: "Tunai".into(),
            status: "paid".into(),
            amount: 92400,
            cash_received: Some(100000),
            change: Some(7600),
            edc: None,
        },
    }
}
