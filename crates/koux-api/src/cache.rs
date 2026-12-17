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
}

impl CacheTag {
    pub const ALL: [CacheTag; 13] = [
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
/// con Singleflight / Coalescing para evitar cache stampede.
pub struct ReactiveCache {
    epochs: [AtomicU64; 13],
    invalidations: [AtomicU64; 13],
    hits: AtomicU64,
    misses: AtomicU64,
    coalesced: AtomicU64,
    entries: RwLock<HashMap<String, CacheEntry>>,
    inflight: Mutex<HashMap<String, Arc<Notify>>>,
}

impl Default for ReactiveCache {
    fn default() -> Self {
        Self::new()
    }
}

impl ReactiveCache {
    pub fn new() -> Self {
        Self {
            epochs: std::array::from_fn(|_| AtomicU64::new(1)),
            invalidations: std::array::from_fn(|_| AtomicU64::new(0)),
            hits: AtomicU64::new(0),
            misses: AtomicU64::new(0),
            coalesced: AtomicU64::new(0),
            entries: RwLock::new(HashMap::new()),
            inflight: Mutex::new(HashMap::new()),
        }
    }

    #[inline]
    pub fn epoch(&self, tag: CacheTag) -> u64 {
        self.epochs[tag.idx()].load(Ordering::Acquire)
    }

    /// Incrementa únicamente los epochs de los tags afectados y descarta entradas dependientes.
    pub fn invalidate(&self, tags: &[CacheTag]) {
        if tags.is_empty() {
            return;
        }
        for &t in tags {
            self.epochs[t.idx()].fetch_add(1, Ordering::AcqRel);
            self.invalidations[t.idx()].fetch_add(1, Ordering::Relaxed);
        }
        if let Ok(mut map) = self.entries.write() {
            map.retain(|_, entry| {
                entry
                    .tag_epochs
                    .iter()
                    .all(|(t, ep)| self.epoch(*t) == *ep)
            });
        }
    }

    pub fn invalidate_all(&self) {
        self.invalidate(&CacheTag::ALL);
    }

    fn try_get_fresh(&self, key: &str) -> Option<Arc<Vec<u8>>> {
        let map = self.entries.read().ok()?;
        let entry = map.get(key)?;
        let fresh = entry
            .tag_epochs
            .iter()
            .all(|(t, ep)| self.epoch(*t) == *ep);
        if fresh {
            Some(entry.payload.clone())
        } else {
            None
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

        // Singleflight / Coalescing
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
            // Fallback si el líder falló o se invalidó durante la espera
            self.misses.fetch_add(1, Ordering::Relaxed);
            let data = loader().await?;
            return Ok(Arc::new(data));
        }

        self.misses.fetch_add(1, Ordering::Relaxed);
        // Capturamos epochs ANTES de ejecutar la query: si ocurre una mutación en vuelo,
        // la entrada no quedará marcada como fresca respecto del nuevo epoch.
        let snapshot: Vec<(CacheTag, u64)> = tags.iter().map(|&t| (t, self.epoch(t))).collect();

        let res = loader().await;

        let notify_done = {
            let mut inf = self.inflight.lock().unwrap();
            inf.remove(key)
        };

        match res {
            Ok(bytes) => {
                let arc = Arc::new(bytes);
                let still_valid = snapshot.iter().all(|(t, ep)| self.epoch(*t) == *ep);
                if still_valid {
                    if let Ok(mut map) = self.entries.write() {
                        // Límite defensivo de memoria
                        if map.len() > 2048 {
                            map.clear();
                        }
                        map.insert(
                            key.to_string(),
                            CacheEntry {
                                payload: arc.clone(),
                                tag_epochs: snapshot,
                            },
                        );
                    }
                }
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

/// Mapeo declarativo de rutas mutantes (POST/PUT/PATCH/DELETE) a tags de dependencia afectados.
pub fn tags_for_mutation_path(path: &str) -> Vec<CacheTag> {
    let p = path.to_ascii_lowercase();
    let mut tags = Vec::new();
    if p.contains("/pedidos") || p.contains("/ventas") || p.contains("/detalles") || p.contains("/devoluciones") {
        tags.extend([CacheTag::Pedidos, CacheTag::Ventas, CacheTag::Stock, CacheTag::Notificaciones]);
    }
    if p.contains("/stock") || p.contains("/unidades") || p.contains("/depositos") || p.contains("/enviar-a-") {
        tags.extend([CacheTag::Stock, CacheTag::Modelos, CacheTag::Talleres, CacheTag::Notificaciones]);
    }
    if p.contains("/modelos") || p.contains("/precios") || p.contains("/tipo-cambio") || p.contains("/canales") {
        tags.extend([CacheTag::Modelos, CacheTag::Precios, CacheTag::Ventas]);
    }
    if p.contains("/talleres") {
        tags.extend([CacheTag::Talleres, CacheTag::Stock]);
    }
    if p.contains("/insumos") || p.contains("/proveedores") || p.contains("/costos") {
        tags.extend([CacheTag::Insumos, CacheTag::Precios, CacheTag::Modelos]);
    }
    if p.contains("/chat") || p.contains("/webhooks/meta") {
        tags.push(CacheTag::ChatUnread);
    }
    if p.contains("/notificaciones") {
        tags.push(CacheTag::Notificaciones);
    }
    if p.contains("/fiscal") {
        tags.extend([CacheTag::Fiscal, CacheTag::Ventas]);
    }
    if p.contains("/competencia") {
        tags.push(CacheTag::Competencia);
    }
    if p.contains("/meta") {
        tags.extend([CacheTag::Meta, CacheTag::Configuracion, CacheTag::ChatUnread]);
    }
    if p.contains("/ajustes") || p.contains("/configuracion") || p.contains("/usuarios") {
        tags.push(CacheTag::Configuracion);
    }
    if p.contains("/importaciones") || p.contains("/ml/") || p.contains("/woo/") {
        tags.extend([CacheTag::Pedidos, CacheTag::Ventas, CacheTag::Precios, CacheTag::ChatUnread]);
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

        // Hit sin invalidación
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

        // Invalidar tag no relacionado NO descarta k1
        cache.invalidate(&[CacheTag::Talleres]);
        let v3 = cache
            .get_or_load_string("k1", &[CacheTag::Ventas, CacheTag::Pedidos], || async move {
                Ok::<_, ()>("v3".to_string())
            })
            .await
            .unwrap();
        assert_eq!(v3, "v1");

        // Invalidar tag dependiente SÍ recalcula k1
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
