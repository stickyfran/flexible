use base64::{engine::general_purpose::STANDARD, Engine};
use hmac::{Hmac, Mac};
use pbkdf2::pbkdf2_hmac;
use sha2::Sha256;

type HmacSha256 = Hmac<Sha256>;

/// Verifica un hash de contraseña de Django (`pbkdf2_sha256$<iter>$<salt>$<b64_hash>`).
pub fn verify_django_password(password: &str, encoded: &str) -> bool {
    let parts: Vec<&str> = encoded.split('$').collect();
    if parts.len() != 4 || parts[0] != "pbkdf2_sha256" {
        return false;
    }
    let Ok(iterations) = parts[1].parse::<u32>() else {
        return false;
    };
    let salt = parts[2].as_bytes();
    let Ok(expected) = STANDARD.decode(parts[3]) else {
        return false;
    };
    if expected.len() != 32 {
        return false;
    }

    let mut derived = [0u8; 32];
    pbkdf2_hmac::<Sha256>(password.as_bytes(), salt, iterations, &mut derived);
    constant_time_eq(&derived, &expected)
}

fn constant_time_eq(a: &[u8], b: &[u8]) -> bool {
    if a.len() != b.len() {
        return false;
    }
    let mut diff = 0u8;
    for (x, y) in a.iter().zip(b.iter()) {
        diff |= x ^ y;
    }
    diff == 0
}

/// Firma un token de sesión compacto `payload_b64.sig_b64` con HMAC-SHA256.
pub fn sign_session_token(payload: &str, secret: &[u8]) -> String {
    let payload_b64 = STANDARD.encode(payload.as_bytes());
    let mut mac = HmacSha256::new_from_slice(secret).expect("HMAC key");
    mac.update(payload_b64.as_bytes());
    let sig_b64 = STANDARD.encode(mac.finalize().into_bytes());
    format!("{payload_b64}.{sig_b64}")
}

/// Verifica y decodifica un token firmado por `sign_session_token`.
pub fn verify_session_token(token: &str, secret: &[u8]) -> Option<String> {
    let (payload_b64, sig_b64) = token.split_once('.')?;
    let sig_bytes = STANDARD.decode(sig_b64).ok()?;
    let mut mac = HmacSha256::new_from_slice(secret).ok()?;
    mac.update(payload_b64.as_bytes());
    mac.verify_slice(&sig_bytes).ok()?;
    let payload_bytes = STANDARD.decode(payload_b64).ok()?;
    String::from_utf8(payload_bytes).ok()
}

pub fn hash_django_password(password: &str, salt: &str, iterations: u32) -> String {
    let mut derived = [0u8; 32];
    pbkdf2_hmac::<Sha256>(password.as_bytes(), salt.as_bytes(), iterations, &mut derived);
    format!("pbkdf2_sha256${iterations}${salt}${}", STANDARD.encode(derived))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn test_django_pbkdf2_and_token() {
        let encoded = hash_django_password("koux_secret", "testsalt123", 1000);
        assert!(verify_django_password("koux_secret", &encoded));
        assert!(!verify_django_password("wrong", &encoded));

        let tok = sign_session_token("1:Koux:staff", b"my-secret");
        assert_eq!(
            verify_session_token(&tok, b"my-secret").as_deref(),
            Some("1:Koux:staff")
        );
        assert!(verify_session_token(&tok, b"other-secret").is_none());
    }
}
