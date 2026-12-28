use serde::Serialize;
use std::collections::HashMap;
use std::future::Future;
use std::sync::atomic::{AtomicU64, Ordering};
use std::sync::{Arc, Mutex, RwLock};
use tokio::sync::Notify;

#[derive(Debug, Clone, Copy, PartialEq, Eq, Hash, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum CacheTag {
    Ventas,
    Pedidos,
    Stock,
    Modelos,
    Talleres,
    Insumos,
    Precios,
    ChatUnread,
    Notificaciones,
    Configuracion,
    Fiscal,
    Competencia,
    Meta,
    WooCommerce,
    MercadoLibre,
    Depositos,
    Clientes,
    Reportes,
    Correo,
    Usuarios,
}

const TAG_COUNT: usize = 20;

impl CacheTag {
    pub const ALL: [CacheTag; TAG_COUNT] = [
        CacheTag::Ventas,
        CacheTag::Pedidos,
        CacheTag::Stock,
        CacheTag::Modelos,
        CacheTag::Talleres,
        CacheTag::Insumos,
        CacheTag::Precios,
        CacheTag::ChatUnread,
        CacheTag::Notificaciones,
        CacheTag::Configuracion,
        CacheTag::Fiscal,
        CacheTag::Competencia,
        CacheTag::Meta,
        CacheTag::WooCommerce,
        CacheTag::MercadoLibre,
        CacheTag::Depositos,
        CacheTag::Clientes,
        CacheTag::Reportes,
        CacheTag::Correo,
        CacheTag::Usuarios,
    ];

    pub const fn idx(self) -> usize {
        self as usize
    }

    pub const fn as_str(self) -> &'static str {
        match self {
            CacheTag::Ventas => "ventas",
            CacheTag::Pedidos => "pedidos",
            CacheTag::Stock => "stock",
            CacheTag::Modelos => "modelos",
            CacheTag::Talleres => "talleres",
            CacheTag::Insumos => "insumos",
            CacheTag::Precios => "precios",
            CacheTag::ChatUnread => "chat_unread",
            CacheTag::Notificaciones => "notificaciones",
            CacheTag::Configuracion => "configuracion",
            CacheTag::Fiscal => "fiscal",
            CacheTag::Competencia => "competencia",
            CacheTag::Meta => "meta",
            CacheTag::WooCommerce => "woocommerce",
            CacheTag::MercadoLibre => "mercadolibre",
            CacheTag::Depositos => "depositos",
            CacheTag::Clientes => "clientes",
            CacheTag::Reportes => "reportes",
            CacheTag::Correo => "correo",
            CacheTag::Usuarios => "usuarios",
        }
    }
}

#[derive(Clone)]
struct CacheEntry {
    payload: Arc<Vec<u8>>,
    tag_epochs: Vec<(CacheTag, u64)>,
}

#[derive(Debug, Serialize)]
pub struct TagMetric {
    pub tag: &'static str,
    pub epoch: u64,
    pub invalidations: u64,
}

#[derive(Debug, Serialize)]
pub struct CacheStats {
    pub hits: u64,
    pub misses: u64,
    pub coalesced: u64,
    pub hit_ratio_pct: f64,
    pub entries_cached: usize,
    pub tags: Vec<TagMetric>,
}

/// Motor de caché reactivo por epochs/dependencias (sin expiración ciega por TTL),
/// con Singleflight / Coalescing y pruning inteligente de épocas vencidas.
pub struct ReactiveCache {
    epochs: [AtomicU64; TAG_COUNT],
    invalidations: [AtomicU64; TAG_COUNT],
    hits: AtomicU64,
    misses: AtomicU64,
    coalesced: AtomicU64,
    entries: RwLock<HashMap<String, CacheEntry>>,
    inflight: Mutex<HashMap<String, Arc<Notify>>>,
    epoch_tx: tokio::sync::broadcast::Sender<Vec<(CacheTag, u64)>>,
}

impl Default for ReactiveCache {
    fn default() -> Self {
        Self::new()
    }
}

impl ReactiveCache {
    pub fn new() -> Self {
        let (epoch_tx, _) = tokio::sync::broadcast::channel(128);
        Self {
            epochs: std::array::from_fn(|_| AtomicU64::new(1)),
            invalidations: std::array::from_fn(|_| AtomicU64::new(0)),
            hits: AtomicU64::new(0),
            misses: AtomicU64::new(0),
            coalesced: AtomicU64::new(0),
            entries: RwLock::new(HashMap::new()),
            inflight: Mutex::new(HashMap::new()),
            epoch_tx,
        }
    }

    pub fn subscribe_epochs(&self) -> tokio::sync::broadcast::Receiver<Vec<(CacheTag, u64)>> {
        self.epoch_tx.subscribe()
    }

    pub fn all_epochs_map(&self) -> serde_json::Map<String, serde_json::Value> {
        let mut map = serde_json::Map::with_capacity(TAG_COUNT);
        for &t in &CacheTag::ALL {
            map.insert(t.as_str().to_string(), serde_json::Value::from(self.epoch(t)));
        }
        map
    }

    #[inline]
    pub fn epoch(&self, tag: CacheTag) -> u64 {
        self.epochs[tag.idx()].load(Ordering::Acquire)
    }

    pub fn snapshot(&self, tags: &[CacheTag]) -> Vec<(CacheTag, u64)> {
        tags.iter().map(|&t| (t, self.epoch(t))).collect()
    }

    /// Incrementa únicamente los epochs de los tags afectados y descarta entradas dependientes.
    pub fn invalidate(&self, tags: &[CacheTag]) {
        if tags.is_empty() {
            return;
        }
        let mut changed = Vec::with_capacity(tags.len());
        for &t in tags {
            let next_ep = self.epochs[t.idx()].fetch_add(1, Ordering::AcqRel) + 1;
            self.invalidations[t.idx()].fetch_add(1, Ordering::Relaxed);
            changed.push((t, next_ep));
        }
        if let Ok(mut map) = self.entries.write() {
            map.retain(|_, entry| entry.tag_epochs.iter().all(|(t, ep)| self.epoch(*t) == *ep));
        }
        let _ = self.epoch_tx.send(changed);
    }

    pub fn invalidate_all(&self) {
        self.invalidate(&CacheTag::ALL);
    }

    pub fn try_get_fresh(&self, key: &str) -> Option<Arc<Vec<u8>>> {
        let map = self.entries.read().ok()?;
        let entry = map.get(key)?;
        let fresh = entry.tag_epochs.iter().all(|(t, ep)| self.epoch(*t) == *ep);
        if fresh {
            Some(entry.payload.clone())
        } else {
            None
        }
    }

    pub fn record_hit(&self) {
        self.hits.fetch_add(1, Ordering::Relaxed);
    }

    pub fn record_miss(&self) {
        self.misses.fetch_add(1, Ordering::Relaxed);
    }

    /// Almacena bytes solo si el snapshot capturado ANTES de cargar sigue vigente.
    pub fn insert_if_fresh(&self, key: &str, bytes: Vec<u8>, snapshot: Vec<(CacheTag, u64)>) {
        if !snapshot.iter().all(|(t, ep)| self.epoch(*t) == *ep) {
            return;
        }
        if let Ok(mut map) = self.entries.write() {
            if map.len() > 2048 {
                map.retain(|_, entry| entry.tag_epochs.iter().all(|(t, ep)| self.epoch(*t) == *ep));
                if map.len() > 2048 {
                    let excess = map.len() - 1536;
                    let keys_to_drop: Vec<String> = map.keys().take(excess).cloned().collect();
                    for k in keys_to_drop {
                        map.remove(&k);
                    }
                }
            }
            map.insert(
                key.to_string(),
                CacheEntry {
                    payload: Arc::new(bytes),
                    tag_epochs: snapshot,
                },
            );
        }
    }

    /// Obtiene el valor en caché si todos sus tags siguen vigentes; si no, aplica Singleflight
    /// para que solo 1 request ejecute `loader` y el resto espere el resultado.
    pub async fn get_or_load_bytes<F, Fut, E>(
        &self,
        key: &str,
        tags: &[CacheTag],
        loader: F,
    ) -> Result<Arc<Vec<u8>>, E>
    where
        F: FnOnce() -> Fut,
        Fut: Future<Output = Result<Vec<u8>, E>>,
    {
        if let Some(hit) = self.try_get_fresh(key) {
            self.hits.fetch_add(1, Ordering::Relaxed);
            return Ok(hit);
        }

        let wait_notify: Option<Arc<Notify>> = {
            let mut inf = self.inflight.lock().unwrap();
            if let Some(existing) = inf.get(key) {
                Some(existing.clone())
            } else {
                inf.insert(key.to_string(), Arc::new(Notify::new()));
                None
            }
        };

        if let Some(notify) = wait_notify {
            self.coalesced.fetch_add(1, Ordering::Relaxed);
            notify.notified().await;
            if let Some(hit) = self.try_get_fresh(key) {
                self.hits.fetch_add(1, Ordering::Relaxed);
                return Ok(hit);
            }
            self.misses.fetch_add(1, Ordering::Relaxed);
            let data = loader().await?;
            return Ok(Arc::new(data));
        }

        self.misses.fetch_add(1, Ordering::Relaxed);
        let snapshot = self.snapshot(tags);
        let res = loader().await;

        let notify_done = {
            let mut inf = self.inflight.lock().unwrap();
            inf.remove(key)
        };

        match res {
            Ok(bytes) => {
                let arc = Arc::new(bytes.clone());
                self.insert_if_fresh(key, bytes, snapshot);
                if let Some(n) = notify_done {
                    n.notify_waiters();
                }
                Ok(arc)
            }
            Err(e) => {
                if let Some(n) = notify_done {
                    n.notify_waiters();
                }
                Err(e)
            }
        }
    }

    pub async fn get_or_load_string<F, Fut, E>(
        &self,
        key: &str,
        tags: &[CacheTag],
        loader: F,
    ) -> Result<String, E>
    where
        F: FnOnce() -> Fut,
        Fut: Future<Output = Result<String, E>>,
    {
        let bytes = self
            .get_or_load_bytes(key, tags, || async { loader().await.map(|s| s.into_bytes()) })
            .await?;
        Ok(String::from_utf8_lossy(&bytes).into_owned())
    }

    pub async fn get_or_load_json<T, F, Fut, E>(
        &self,
        key: &str,
        tags: &[CacheTag],
        loader: F,
    ) -> Result<serde_json::Value, E>
    where
        T: Serialize,
        F: FnOnce() -> Fut,
        Fut: Future<Output = Result<T, E>>,
    {
        let bytes = self
            .get_or_load_bytes(key, tags, || async {
                let val = loader().await?;
                Ok(serde_json::to_vec(&val).unwrap_or_else(|_| b"{}".to_vec()))
            })
            .await?;
        Ok(serde_json::from_slice(&bytes).unwrap_or(serde_json::Value::Null))
    }

    pub fn stats(&self) -> CacheStats {
        let hits = self.hits.load(Ordering::Relaxed);
        let misses = self.misses.load(Ordering::Relaxed);
        let coalesced = self.coalesced.load(Ordering::Relaxed);
        let total = hits + misses;
        let hit_ratio_pct = if total > 0 {
            ((hits as f64 / total as f64) * 1000.0).round() / 10.0
        } else {
            0.0
        };
        let entries_cached = self.entries.read().map(|m| m.len()).unwrap_or(0);
        let tags = CacheTag::ALL
            .iter()
            .map(|&t| TagMetric {
                tag: t.as_str(),
                epoch: self.epoch(t),
                invalidations: self.invalidations[t.idx()].load(Ordering::Relaxed),
            })
            .collect();
        CacheStats {
            hits,
            misses,
            coalesced,
            hit_ratio_pct,
            entries_cached,
            tags,
        }
    }
}

/// Formatea un snapshot de epochs en un header compacto `tag=epoch,tag=epoch`.
pub fn format_epochs_header(snapshot: &[(CacheTag, u64)]) -> String {
    let mut out = String::with_capacity(snapshot.len() * 14);
    for (i, (t, ep)) in snapshot.iter().enumerate() {
        if i > 0 {
            out.push(',');
        }
        out.push_str(t.as_str());
        out.push('=');
        out.push_str(&ep.to_string());
    }
    out
}

/// ETag rápido determinístico (FNV-1a 64-bit) por usuario + contenido.
pub fn compute_etag(uid: i32, body: &[u8]) -> String {
    let mut hash: u64 = 0xcbf29ce484222325;
    for b in uid.to_le_bytes() {
        hash ^= b as u64;
        hash = hash.wrapping_mul(0x100000001b3);
    }
    for &b in body {
        hash ^= b as u64;
        hash = hash.wrapping_mul(0x100000001b3);
    }
    format!("\"{hash:016x}\"")
}

/// Mapeo declarativo de rutas de lectura GET cacheables en `ReactiveCache` (por usuario + URI).
/// Devuelve `None` para rutas dinámicas de auth, streaming SSE, diagnósticos de caché o descargas binarias.
pub fn tags_for_read_path(path: &str) -> Option<Vec<CacheTag>> {
    let p = path.to_ascii_lowercase();
    if p == "/"
        || p.starts_with("/static/")
        || p.starts_with("/media/")
        || p.starts_with("/login")
        || p.starts_with("/logout")
        || p.starts_with("/api/cache/")
        || p.starts_with("/api/auth/")
        || p.starts_with("/chat/api/")
        || p == "/chat"
        || p.starts_with("/chat/")
        || p.starts_with("/webhooks/")
        || p.contains("/imprimir")
        || p.contains("/etiqueta")
        || p.contains("/descargar")
        || p.contains("/exportar")
        || p.contains("/test-conexion")
        || p.contains("/prefill")
    {
        return None;
    }

    if p.starts_with("/partials/channels/ml-") || p.starts_with("/api/channels/ml-") {
        return Some(vec![CacheTag::MercadoLibre, CacheTag::Modelos, CacheTag::Stock, CacheTag::Precios]);
    }
    if p.starts_with("/partials/channels/woo-") || p.starts_with("/api/channels/woo-") {
        return Some(vec![CacheTag::WooCommerce, CacheTag::Modelos, CacheTag::Stock, CacheTag::Precios]);
    }
    if p.starts_with("/partials/channels/meta-") || p.starts_with("/meta") || p.starts_with("/api/meta/") {
        return Some(vec![CacheTag::Meta, CacheTag::Modelos, CacheTag::Configuracion]);
    }
    if p.starts_with("/ventas/importaciones/mercadolibre") || p.starts_with("/importaciones/mercadolibre") || p.starts_with("/ml/") {
        return Some(vec![CacheTag::MercadoLibre, CacheTag::Pedidos, CacheTag::Ventas, CacheTag::Modelos, CacheTag::Precios, CacheTag::ChatUnread]);
    }
    if p.starts_with("/ventas/importaciones/woocommerce") || p.starts_with("/importaciones/woocommerce") || p.starts_with("/woo/") {
        return Some(vec![CacheTag::WooCommerce, CacheTag::Pedidos, CacheTag::Ventas, CacheTag::Modelos, CacheTag::Precios]);
    }
    if p.starts_with("/ventas/reportes") || p.starts_with("/reportes") {
        return Some(vec![CacheTag::Reportes, CacheTag::Ventas, CacheTag::Pedidos, CacheTag::CostosOrInsumos()]);
    }
    if p.starts_with("/ventas") {
        return Some(vec![CacheTag::Ventas, CacheTag::Pedidos, CacheTag::Stock, CacheTag::Clientes, CacheTag::Configuracion]);
    }
    if p.starts_with("/pedidos") {
        return Some(vec![CacheTag::Pedidos, CacheTag::Ventas, CacheTag::Stock, CacheTag::Clientes, CacheTag::Correo]);
    }
    if p.starts_with("/clientes") {
        return Some(vec![CacheTag::Clientes, CacheTag::Pedidos, CacheTag::Ventas]);
    }
    if p.starts_with("/logistica") {
        return Some(vec![CacheTag::Correo, CacheTag::Pedidos, CacheTag::Ventas]);
    }
    if p.starts_with("/depositos") {
        return Some(vec![CacheTag::Depositos, CacheTag::Stock, CacheTag::Modelos]);
    }
    if p.starts_with("/stock") || p.starts_with("/unidades") {
        return Some(vec![CacheTag::Stock, CacheTag::Modelos, CacheTag::Depositos, CacheTag::Talleres]);
    }
    if p.starts_with("/modelos") || p.starts_with("/admin/modelos") || p.starts_with("/precios") || p.starts_with("/admin/precios") {
        return Some(vec![CacheTag::Modelos, CacheTag::Stock, CacheTag::Precios, CacheTag::WooCommerce, CacheTag::MercadoLibre]);
    }
    if p.starts_with("/talleres") || p.starts_with("/produccion") {
        return Some(vec![CacheTag::Talleres, CacheTag::Stock, CacheTag::Modelos, CacheTag::Insumos]);
    }
    if p.starts_with("/insumos") || p.starts_with("/proveedores") || p.starts_with("/costos") {
        return Some(vec![CacheTag::Insumos, CacheTag::Precios, CacheTag::Modelos, CacheTag::Reportes]);
    }
    if p.starts_with("/fiscal") {
        return Some(vec![CacheTag::Fiscal, CacheTag::Ventas, CacheTag::Pedidos]);
    }
    if p.starts_with("/competencia") {
        return Some(vec![CacheTag::Competencia, CacheTag::Precios]);
    }
    if p.starts_with("/notificaciones") {
        return Some(vec![CacheTag::Notificaciones]);
    }
    if p.starts_with("/auditoria") {
        return Some(vec![CacheTag::Pedidos, CacheTag::Ventas, CacheTag::Modelos, CacheTag::Precios, CacheTag::Usuarios]);
    }
    if p.starts_with("/chat") {
        return Some(vec![CacheTag::ChatUnread, CacheTag::Configuracion]);
    }
    if p.starts_with("/admin/ajustes") || p.starts_with("/ajustes") {
        return Some(vec![CacheTag::Configuracion, CacheTag::Correo, CacheTag::MercadoLibre, CacheTag::WooCommerce]);
    }
    if p.starts_with("/usuarios") || p.starts_with("/perfil") {
        return Some(vec![CacheTag::Usuarios, CacheTag::Configuracion]);
    }
    None
}

impl CacheTag {
    #[allow(non_snake_case)]
    const fn CostosOrInsumos() -> CacheTag {
        CacheTag::Insumos
    }
}

/// Mapeo declarativo de rutas mutantes (POST/PUT/PATCH/DELETE) a tags de dependencia afectados.
pub fn tags_for_mutation_path(path: &str) -> Vec<CacheTag> {
    let p = path.to_ascii_lowercase();
    let mut tags = Vec::new();
    if p.contains("/pedidos") || p.contains("/ventas") || p.contains("/detalles") || p.contains("/devoluciones") {
        tags.extend([CacheTag::Pedidos, CacheTag::Ventas, CacheTag::Stock, CacheTag::Reportes, CacheTag::Clientes, CacheTag::Notificaciones]);
    }
    if p.contains("/clientes") {
        tags.extend([CacheTag::Clientes, CacheTag::Pedidos, CacheTag::Ventas]);
    }
    if p.contains("/depositos") {
        tags.extend([CacheTag::Depositos, CacheTag::Stock, CacheTag::Modelos]);
    }
    if p.contains("/stock") || p.contains("/unidades") || p.contains("/enviar-a-") || p.contains("/produccion") {
        tags.extend([CacheTag::Stock, CacheTag::Modelos, CacheTag::Talleres, CacheTag::Depositos, CacheTag::Notificaciones]);
    }
    if p.contains("/modelos") || p.contains("/precios") || p.contains("/tipo-cambio") || p.contains("/canales") {
        tags.extend([CacheTag::Modelos, CacheTag::Precios, CacheTag::Ventas, CacheTag::WooCommerce, CacheTag::MercadoLibre, CacheTag::Reportes]);
    }
    if p.contains("/talleres") {
        tags.extend([CacheTag::Talleres, CacheTag::Stock, CacheTag::Modelos]);
    }
    if p.contains("/insumos") || p.contains("/proveedores") || p.contains("/costos") {
        tags.extend([CacheTag::Insumos, CacheTag::Precios, CacheTag::Modelos, CacheTag::Reportes]);
    }
    if p.contains("/correo") || p.contains("/logistica") || p.contains("/envio") {
        tags.extend([CacheTag::Correo, CacheTag::Pedidos, CacheTag::Ventas]);
    }
    if p.contains("/chat") || p.contains("/webhooks/meta") {
        tags.push(CacheTag::ChatUnread);
        if p.contains("/vincular") {
            tags.extend([CacheTag::Ventas, CacheTag::Pedidos]);
        }
    }
    if p.contains("/notificaciones") {
        tags.push(CacheTag::Notificaciones);
    }
    if p.contains("/fiscal") {
        tags.extend([CacheTag::Fiscal, CacheTag::Ventas, CacheTag::Pedidos, CacheTag::Reportes]);
    }
    if p.contains("/competencia") {
        tags.extend([CacheTag::Competencia, CacheTag::Precios]);
    }
    if p.contains("/meta") {
        tags.extend([CacheTag::Meta, CacheTag::Configuracion, CacheTag::ChatUnread]);
    }
    if p.contains("/usuarios") || p.contains("/perfil") || p.contains("/pin") {
        tags.extend([CacheTag::Usuarios, CacheTag::Configuracion]);
    }
    if p.contains("/ajustes") || p.contains("/configuracion") {
        tags.extend([CacheTag::Configuracion, CacheTag::Correo, CacheTag::MercadoLibre, CacheTag::WooCommerce]);
    }
    if p.contains("/importaciones") || p.contains("/ml/") || p.contains("/mercadolibre") {
        tags.extend([CacheTag::MercadoLibre, CacheTag::Pedidos, CacheTag::Ventas, CacheTag::Precios, CacheTag::ChatUnread]);
    }
    if p.contains("/woo") || p.contains("/woocommerce") || p.contains("/prontera") {
        tags.extend([CacheTag::WooCommerce, CacheTag::Pedidos, CacheTag::Ventas, CacheTag::Precios, CacheTag::Modelos]);
    }
    tags
}

#[cfg(test)]
mod tests {
    use super::*;

    #[tokio::test]
    async fn test_reactive_invalidation_and_hit() {
        let cache = ReactiveCache::new();
        let calls = Arc::new(AtomicU64::new(0));

        let c1 = calls.clone();
        let v1 = cache
            .get_or_load_string("k1", &[CacheTag::Ventas, CacheTag::Pedidos], || async move {
                c1.fetch_add(1, Ordering::SeqCst);
                Ok::<_, ()>("v1".to_string())
            })
            .await
            .unwrap();
        assert_eq!(v1, "v1");
        assert_eq!(calls.load(Ordering::SeqCst), 1);

        let c2 = calls.clone();
        let v2 = cache
            .get_or_load_string("k1", &[CacheTag::Ventas, CacheTag::Pedidos], || async move {
                c2.fetch_add(1, Ordering::SeqCst);
                Ok::<_, ()>("v2".to_string())
            })
            .await
            .unwrap();
        assert_eq!(v2, "v1");
        assert_eq!(calls.load(Ordering::SeqCst), 1);

        cache.invalidate(&[CacheTag::Talleres]);
        let v3 = cache
            .get_or_load_string("k1", &[CacheTag::Ventas, CacheTag::Pedidos], || async move {
                Ok::<_, ()>("v3".to_string())
            })
            .await
            .unwrap();
        assert_eq!(v3, "v1");

        cache.invalidate(&[CacheTag::Pedidos]);
        let c4 = calls.clone();
        let v4 = cache
            .get_or_load_string("k1", &[CacheTag::Ventas, CacheTag::Pedidos], || async move {
                c4.fetch_add(1, Ordering::SeqCst);
                Ok::<_, ()>("v4".to_string())
            })
            .await
            .unwrap();
        assert_eq!(v4, "v4");
        assert_eq!(calls.load(Ordering::SeqCst), 2);
    }

    #[tokio::test]
    async fn test_singleflight_coalescing() {
        let cache = Arc::new(ReactiveCache::new());
        let calls = Arc::new(AtomicU64::new(0));

        let mut handles = Vec::new();
        for _ in 0..5 {
            let cache_c = cache.clone();
            let calls_c = calls.clone();
            handles.push(tokio::spawn(async move {
                cache_c
                    .get_or_load_string("heavy", &[CacheTag::Stock], || async move {
                        calls_c.fetch_add(1, Ordering::SeqCst);
                        tokio::time::sleep(std::time::Duration::from_millis(40)).await;
                        Ok::<_, ()>("ok-heavy".to_string())
                    })
                    .await
                    .unwrap()
            }));
        }
        for h in handles {
            assert_eq!(h.await.unwrap(), "ok-heavy");
        }
        assert_eq!(calls.load(Ordering::SeqCst), 1);
        let st = cache.stats();
        assert!(st.coalesced >= 4);
    }
}
