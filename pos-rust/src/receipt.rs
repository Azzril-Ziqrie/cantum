use crate::models::ReceiptResponse;

/// Lebar kertas struk thermal standar F&B (karakter per baris pada font A).
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum PaperWidth {
    Mm58 = 32,
    Mm80 = 48,
}

impl PaperWidth {
    pub fn cols(self) -> usize {
        self as usize
    }
}

/// Format nominal Rupiah bulat dengan pemisah titik (mis. 34700 -> "Rp 34.700").
pub fn format_rupiah(amount: i64) -> String {
    let negative = amount < 0;
    let digits = amount.unsigned_abs().to_string();
    let mut grouped = String::with_capacity(digits.len() + digits.len() / 3);
    for (idx, ch) in digits.chars().rev().enumerate() {
        if idx > 0 && idx % 3 == 0 {
            grouped.push('.');
        }
        grouped.push(ch);
    }
    let formatted: String = grouped.chars().rev().collect();
    if negative {
        format!("-Rp {formatted}")
    } else {
        format!("Rp {formatted}")
    }
}

/// Render struk teks rapi untuk pratinjau terminal / log (58mm atau 80mm).
pub fn render_text(receipt: &ReceiptResponse, width: PaperWidth) -> String {
    let cols = width.cols();
    let sep = "-".repeat(cols);
    let mut out = Vec::new();

    out.push(center(&receipt.brand.name, cols));
    if let Some(tagline) = &receipt.brand.tagline {
        if !tagline.trim().is_empty() {
            out.push(center(tagline, cols));
        }
    }
    out.push(center(&receipt.branch.name, cols));
    if let Some(addr) = &receipt.branch.address {
        if !addr.trim().is_empty() {
            out.push(center(addr, cols));
        }
    }
    out.push(sep.clone());

    out.push(pair("Kode", &receipt.order.code, cols));
    let tipe = if receipt.order.order_type == "takeaway" {
        "Takeaway".to_string()
    } else {
        format!("Dine-in ({})", receipt.order.table_label)
    };
    out.push(pair("Tipe", &tipe, cols));
    if let Some(cust) = &receipt.order.customer_name {
        if !cust.trim().is_empty() {
            out.push(pair("Pelanggan", cust, cols));
        }
    }
    if let Some(cashier) = &receipt.order.cashier_name {
        if !cashier.trim().is_empty() {
            out.push(pair("Kasir", cashier, cols));
        }
    }
    out.push(sep.clone());

    for line in &receipt.lines {
        out.push(truncate(&line.name, cols));
        let qty_price = format!("{} x {}", line.qty, format_rupiah(line.unit_price as i64));
        out.push(pair(&qty_price, &format_rupiah(line.line_total as i64), cols));
        for modifier in &line.modifiers {
            out.push(truncate(&format!("  + {modifier}"), cols));
        }
        if let Some(note) = &line.note {
            if !note.trim().is_empty() {
                out.push(truncate(&format!("  * {note}"), cols));
            }
        }
    }
    out.push(sep.clone());

    let t = &receipt.totals;
    out.push(pair("Subtotal", &format_rupiah(t.subtotal as i64), cols));
    if t.discount > 0 {
        let label = t.discount_label.as_deref().unwrap_or("Diskon");
        out.push(pair(label, &format_rupiah(-(t.discount as i64)), cols));
    }
    if t.service > 0 {
        out.push(pair("Service", &format_rupiah(t.service as i64), cols));
    }
    if t.tax > 0 {
        out.push(pair("Pajak", &format_rupiah(t.tax as i64), cols));
    }
    if t.rounding != 0 {
        out.push(pair("Pembulatan", &format_rupiah(t.rounding), cols));
    }
    out.push(sep.clone());
    out.push(pair("TOTAL", &format_rupiah(t.total as i64), cols));
    out.push(pair("Bayar", &receipt.payment.method_label, cols));

    if let (Some(received), Some(change)) = (receipt.payment.cash_received, receipt.payment.change) {
        out.push(pair("Tunai", &format_rupiah(received as i64), cols));
        out.push(pair("Kembali", &format_rupiah(change as i64), cols));
    }
    if let Some(edc) = &receipt.payment.edc {
        if let Some(provider) = &edc.provider {
            out.push(pair("EDC", provider, cols));
        }
        if let Some(code) = &edc.approval_code {
            out.push(pair("Approval", code, cols));
        }
        if let Some(last4) = &edc.card_last4 {
            out.push(pair("Kartu", &format!("****{last4}"), cols));
        }
    }

    out.push(sep);
    out.push(center("Terima kasih!", cols));

    out.join("\n")
}

/// Bangun urutan byte ESC/POS mentah siap kirim ke printer thermal USB/LAN (58mm/80mm).
pub fn build_escpos(receipt: &ReceiptResponse, width: PaperWidth) -> Vec<u8> {
    let mut bytes = Vec::with_capacity(512);

    // ESC @ — Reset printer
    bytes.extend_from_slice(&[0x1B, 0x40]);
    // ESC a 1 — Center align + ESC E 1 — Bold ON untuk nama brand
    bytes.extend_from_slice(&[0x1B, 0x61, 0x01, 0x1B, 0x45, 0x01]);
    bytes.extend_from_slice(receipt.brand.name.as_bytes());
    bytes.push(b'\n');
    // ESC E 0 — Bold OFF + ESC a 0 — Left align
    bytes.extend_from_slice(&[0x1B, 0x45, 0x00, 0x1B, 0x61, 0x00]);

    let body = render_text(receipt, width);
    // Lewati baris pertama karena nama brand sudah dicetak bold di atas
    for line in body.lines().skip(1) {
        bytes.extend_from_slice(line.as_bytes());
        bytes.push(b'\n');
    }

    // Feed 3 baris lalu GS V 66 0 — Partial cut
    bytes.extend_from_slice(b"\n\n\n");
    bytes.extend_from_slice(&[0x1D, 0x56, 0x42, 0x00]);

    bytes
}

fn pair(left: &str, right: &str, cols: usize) -> String {
    let left_len = left.chars().count();
    let right_len = right.chars().count();
    if left_len + right_len + 1 >= cols {
        let max_left = cols.saturating_sub(right_len + 1);
        return format!("{} {right}", truncate(left, max_left));
    }
    let spaces = cols - left_len - right_len;
    format!("{left}{}{right}", " ".repeat(spaces))
}

fn center(text: &str, cols: usize) -> String {
    let trimmed = truncate(text.trim(), cols);
    let len = trimmed.chars().count();
    if len >= cols {
        return trimmed;
    }
    let pad = (cols - len) / 2;
    format!("{}{trimmed}", " ".repeat(pad))
}

fn truncate(text: &str, max_chars: usize) -> String {
    text.chars().take(max_chars).collect()
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::models::*;

    fn sample_cash_receipt() -> ReceiptResponse {
        ReceiptResponse {
            brand: ReceiptBrand {
                name: "Cantum Kopi".into(),
                tagline: Some("Kopi Segar Setiap Hari".into()),
            },
            branch: ReceiptBranch {
                id: 1,
                name: "Cabang Kemang".into(),
                address: Some("Jl. Kemang No. 10".into()),
            },
            order: ReceiptOrder {
                code: "OP261231K8M2P9QR".into(),
                order_type: "takeaway".into(),
                source: "pos".into(),
                table_label: "Takeaway".into(),
                customer_name: Some("Satjan Lingga".into()),
                cashier_name: Some("Cut Mutia".into()),
                status: "paid".into(),
                created_at: None,
                paid_at: None,
            },
            lines: vec![ReceiptLine {
                name: "Es Kopi Susu".into(),
                qty: 2,
                unit_price: 25000,
                line_total: 50000,
                modifiers: vec!["Besar".into()],
                note: Some("Es sedikit".into()),
            }],
            totals: ReceiptTotals {
                subtotal: 50000,
                discount: 5000,
                discount_label: Some("HEMAT10".into()),
                service: 2250,
                tax: 4725,
                rounding: 25,
                total: 52000,
            },
            payment: ReceiptPayment {
                method: "cash".into(),
                method_label: "Tunai".into(),
                status: "paid".into(),
                amount: 52000,
                cash_received: Some(100000),
                change: Some(48000),
                edc: None,
            },
        }
    }

    #[test]
    fn formats_rupiah_with_dot_separator() {
        assert_eq!(format_rupiah(0), "Rp 0");
        assert_eq!(format_rupiah(34700), "Rp 34.700");
        assert_eq!(format_rupiah(1_250_000), "Rp 1.250.000");
        assert_eq!(format_rupiah(-5000), "-Rp 5.000");
    }

    #[test]
    fn renders_58mm_text_receipt_within_column_bounds() {
        let rendered = render_text(&sample_cash_receipt(), PaperWidth::Mm58);
        assert!(rendered.contains("Cantum Kopi"));
        assert!(rendered.contains("Takeaway"));
        assert!(rendered.contains("Rp 52.000"));
        assert!(rendered.contains("Rp 48.000"));
        for line in rendered.lines() {
            assert!(line.chars().count() <= 32, "Baris kepanjangan: {line}");
        }
    }

    #[test]
    fn builds_escpos_bytes_with_init_and_partial_cut() {
        let bytes = build_escpos(&sample_cash_receipt(), PaperWidth::Mm80);
        assert!(bytes.starts_with(&[0x1B, 0x40]));
        assert!(bytes.ends_with(&[0x1D, 0x56, 0x42, 0x00]));
    }
}
