use serde::{Deserialize, Serialize};

/// Kontrak JSON 1:1 dengan Laravel POS API (`onepay/docs/POS.md`).
/// Semua nominal uang memakai integer Rupiah (i64/u64) — tanpa floating point.

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct BootstrapResponse {
    pub branch: BranchInfo,
    pub settings: BranchSettings,
    pub categories: Vec<CategoryDto>,
    pub menu: Vec<MenuItemDto>,
    pub tables: Vec<TableDto>,
    pub order_types: Vec<OrderTypeDto>,
    pub payment_methods: Vec<PaymentMethodDto>,
    pub promos: Vec<PromoDto>,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct BranchInfo {
    pub id: u64,
    pub name: String,
    pub is_open: bool,
    pub rules: Vec<String>,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct BranchSettings {
    pub tax_percent: f64,
    pub service_percent: f64,
    pub rounding_to: u64,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct CategoryDto {
    pub id: u64,
    pub name: String,
    pub sort_order: i32,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct MenuItemDto {
    pub id: u64,
    pub category_id: u64,
    pub name: String,
    pub description: Option<String>,
    pub is_best_seller: bool,
    pub photo_url: Option<String>,
    pub is_bundle: bool,
    pub price: u64,
    pub groups: Vec<ModifierGroupDto>,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct ModifierGroupDto {
    pub id: u64,
    pub name: String,
    pub required: bool,
    pub options: Vec<ModifierOptionDto>,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct ModifierOptionDto {
    pub id: u64,
    pub name: String,
    pub price_delta: i64,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct TableDto {
    pub id: u64,
    pub label: String,
    pub seats: u32,
    pub area: String,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct OrderTypeDto {
    pub code: String,
    pub label: String,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct PaymentMethodDto {
    pub code: String,
    pub label: String,
    pub kind: String,
    pub min: u64,
    pub max: u64,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct PromoDto {
    pub name: String,
    pub description: Option<String>,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct CartLine {
    pub item_id: u64,
    pub qty: u32,
    #[serde(default, skip_serializing_if = "Vec::is_empty")]
    pub modifiers: Vec<u64>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub note: Option<String>,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct QuoteRequest {
    pub branch_id: u64,
    pub order_type: String,
    pub cart: Vec<CartLine>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub promo_code: Option<String>,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct QuoteResponse {
    pub subtotal: u64,
    pub discount: u64,
    pub discount_label: Option<String>,
    pub service: u64,
    pub tax: u64,
    pub rounding: i64,
    pub total: u64,
}

#[derive(Debug, Clone, Default, Serialize, Deserialize)]
pub struct CustomerInput {
    #[serde(skip_serializing_if = "Option::is_none")]
    pub name: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub phone: Option<String>,
}

#[derive(Debug, Clone, Default, Serialize, Deserialize)]
pub struct EdcInput {
    #[serde(skip_serializing_if = "Option::is_none")]
    pub provider: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub approval_code: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub card_last4: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub note: Option<String>,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct CreateOrderRequest {
    pub branch_id: u64,
    pub order_type: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub dining_table_id: Option<u64>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub customer: Option<CustomerInput>,
    pub cart: Vec<CartLine>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub promo_code: Option<String>,
    pub method: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub cash_received: Option<u64>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub edc: Option<EdcInput>,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct CreateOrderResponse {
    pub idempotent_replay: bool,
    pub order: OrderSummary,
    pub payment: PaymentSummary,
    pub receipt_url: String,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct OrderSummary {
    pub id: u64,
    pub code: String,
    pub branch_id: u64,
    pub order_type: String,
    pub source: String,
    pub table_label: String,
    pub status: String,
    pub subtotal: u64,
    pub discount: u64,
    pub discount_label: Option<String>,
    pub service: u64,
    pub tax: u64,
    pub rounding: i64,
    pub total: u64,
    pub paid_at: Option<String>,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct PaymentSummary {
    pub method: String,
    pub method_label: String,
    pub status: String,
    pub amount: u64,
    pub details: Option<serde_json::Value>,
    pub pay_url: Option<String>,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct ReceiptResponse {
    pub brand: ReceiptBrand,
    pub branch: ReceiptBranch,
    pub order: ReceiptOrder,
    pub lines: Vec<ReceiptLine>,
    pub totals: ReceiptTotals,
    pub payment: ReceiptPayment,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct ReceiptBrand {
    pub name: String,
    pub tagline: Option<String>,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct ReceiptBranch {
    pub id: u64,
    pub name: String,
    pub address: Option<String>,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct ReceiptOrder {
    pub code: String,
    pub order_type: String,
    pub source: String,
    pub table_label: String,
    pub customer_name: Option<String>,
    pub cashier_name: Option<String>,
    pub status: String,
    pub created_at: Option<String>,
    pub paid_at: Option<String>,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct ReceiptLine {
    pub name: String,
    pub qty: u32,
    pub unit_price: u64,
    pub line_total: u64,
    #[serde(default)]
    pub modifiers: Vec<String>,
    pub note: Option<String>,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct ReceiptTotals {
    pub subtotal: u64,
    pub discount: u64,
    pub discount_label: Option<String>,
    pub service: u64,
    pub tax: u64,
    pub rounding: i64,
    pub total: u64,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct ReceiptPayment {
    pub method: String,
    pub method_label: String,
    pub status: String,
    pub amount: u64,
    pub cash_received: Option<u64>,
    pub change: Option<u64>,
    pub edc: Option<ReceiptEdc>,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct ReceiptEdc {
    pub provider: Option<String>,
    pub approval_code: Option<String>,
    pub card_last4: Option<String>,
    pub note: Option<String>,
}

#[derive(Debug, Deserialize)]
pub struct ApiErrorBody {
    pub error: Option<String>,
    pub message: Option<String>,
}
