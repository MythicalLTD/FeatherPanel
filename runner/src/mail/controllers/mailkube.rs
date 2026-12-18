//! Mailkube HTTP API controller.

use anyhow::{Context, Result, anyhow};
use reqwest::StatusCode;
use serde_json::{Value, json};
use tracing::info;

use crate::mail::controller::MailController;
use crate::mail::helpers::{
    HTTP_CLIENT, ensure_http_ok, from_header, require_api_key, truncate_body,
};
use crate::types::MailConfig;

const SEND_URL: &str = "https://api.mailkube.com/mta/v1/emails";

pub struct MailkubeController;

impl MailkubeController {
    fn payload(config: &MailConfig, to: &str, subject: &str, body: &str) -> Value {
        json!({
            "from": from_header(config),
            "to": [to],
            "subject": subject,
            "html": body,
        })
    }

    async fn send_to(
        &self,
        url: &str,
        config: &MailConfig,
        to: &str,
        subject: &str,
        body: &str,
    ) -> Result<()> {
        // No Mailkube Rust SDK; the REST API takes one JSON POST.
        require_api_key(config, self.name())?;
        info!("Sending Mailkube API mail to {}", to);
        let response = HTTP_CLIENT
            .post(url)
            .bearer_auth(config.api_key.trim())
            .json(&Self::payload(config, to, subject, body))
            .send()
            .await
            .context("Mailkube API request failed")?;
        let status = response.status();
        if status == StatusCode::TOO_MANY_REQUESTS || status.is_server_error() {
            // Mailkube documents 429 and 5xx as retryable; without "permanent error" in the
            // message, process_mail retries them.
            let body = response.text().await.unwrap_or_default();
            return Err(anyhow!(
                "{} temporary error HTTP {}: {}",
                self.name(),
                status.as_u16(),
                truncate_body(&body, 500)
            ));
        }
        ensure_http_ok(self.name(), response).await
    }
}

impl MailController for MailkubeController {
    fn id(&self) -> &'static str {
        "mailkube"
    }

    fn name(&self) -> &'static str {
        "Mailkube"
    }

    async fn send(&self, config: &MailConfig, to: &str, subject: &str, body: &str) -> Result<()> {
        self.send_to(SEND_URL, config, to, subject, body).await
    }
}

#[cfg(test)]
mod tests {
    use std::sync::{Arc, Mutex};

    use axum::Router;
    use axum::body::{Body, Bytes};
    use axum::extract::State;
    use axum::http::{HeaderMap, Response, header};
    use axum::routing::post;
    use serde_json::{Value, json};

    use super::MailkubeController;
    use crate::mail::controller::MailController;
    use crate::types::MailConfig;

    type Seen = Arc<Mutex<Option<(HeaderMap, Value)>>>;

    fn config(api_key: &str) -> MailConfig {
        MailConfig {
            transport: "mailkube".into(),
            from: "noreply@example.com".into(),
            from_name: "FeatherPanel".into(),
            api_key: api_key.into(),
            ..Default::default()
        }
    }

    fn expected_payload() -> Value {
        json!({
            "from": "FeatherPanel <noreply@example.com>",
            "to": ["user@example.com"],
            "subject": "Welcome",
            "html": "<p>Hello</p>",
        })
    }

    async fn send(url: &str, api_key: &str) -> anyhow::Result<()> {
        MailkubeController
            .send_to(
                url,
                &config(api_key),
                "user@example.com",
                "Welcome",
                "<p>Hello</p>",
            )
            .await
    }

    /// A URL on a loopback port nothing listens on.
    async fn closed_url() -> String {
        let listener = tokio::net::TcpListener::bind("127.0.0.1:0").await.unwrap();
        let addr = listener.local_addr().unwrap();
        drop(listener);
        format!("http://{}/mta/v1/emails", addr)
    }

    /// Serves `POST /mta/v1/emails` on loopback, records the request and answers with the given
    /// status, headers and body. `Connection: close` keeps the shared client from pooling a
    /// connection past this test's runtime.
    async fn stub(
        status: u16,
        headers: &'static [(&'static str, &'static str)],
        reply: Value,
    ) -> (String, Seen) {
        let seen: Seen = Arc::default();
        let reply = reply.to_string();
        let handler = move |State(seen): State<Seen>, request_headers: HeaderMap, body: Bytes| {
            let reply = reply.clone();
            async move {
                let request: Value = serde_json::from_slice(&body).unwrap_or(Value::Null);
                *seen.lock().unwrap() = Some((request_headers, request));
                let mut response = Response::builder()
                    .status(status)
                    .header(header::CONNECTION, "close")
                    .header(header::CONTENT_TYPE, "application/json");
                for (name, value) in headers {
                    response = response.header(*name, *value);
                }
                response.body(Body::from(reply)).unwrap()
            }
        };
        let app = Router::new()
            .route("/mta/v1/emails", post(handler))
            .with_state(seen.clone());
        let listener = tokio::net::TcpListener::bind("127.0.0.1:0").await.unwrap();
        let addr = listener.local_addr().unwrap();
        tokio::spawn(async move { axum::serve(listener, app).await.unwrap() });
        (format!("http://{}/mta/v1/emails", addr), seen)
    }

    fn error_envelope(name: &str, status: u16) -> Value {
        json!({ "name": name, "message": "Rejected by the stub", "statusCode": status })
    }

    #[test]
    fn payload_maps_the_message() {
        let payload = MailkubeController::payload(
            &config("mk_test"),
            "user@example.com",
            "Welcome",
            "<p>Hello</p>",
        );
        assert_eq!(payload, expected_payload());
    }

    #[tokio::test]
    async fn requires_an_api_key() {
        let err = send(&closed_url().await, "  ").await.unwrap_err();
        assert_eq!(err.to_string(), "Mailkube requires mail_api_key");
    }

    #[test]
    fn id_and_name() {
        assert_eq!(MailkubeController.id(), "mailkube");
        assert_eq!(MailkubeController.name(), "Mailkube");
    }

    #[tokio::test]
    async fn posts_the_message_to_the_api() {
        let reply = json!({ "id": "em_stub", "message_id": "<stub@mailkube.test>" });
        let (url, seen) = stub(200, &[], reply).await;

        send(&url, " mk_test ").await.unwrap();

        let (headers, request) = seen
            .lock()
            .unwrap()
            .take()
            .expect("the stub saw no request");
        assert_eq!(headers[header::AUTHORIZATION], "Bearer mk_test");
        assert_eq!(headers[header::CONTENT_TYPE], "application/json");
        let user_agent = headers[header::USER_AGENT].to_str().unwrap();
        assert!(
            user_agent.starts_with("FeatherPanel-async-runner/"),
            "{}",
            user_agent
        );
        assert_eq!(request, expected_payload());
    }

    #[tokio::test]
    async fn client_errors_are_permanent() {
        let cases = [
            (400, "invalid_request_body"),
            (403, "invalid_api_key"),
            (413, "payload_too_large"),
            (422, "from_domain_not_allowed"),
        ];
        for (status, name) in cases {
            let (url, _) = stub(status, &[], error_envelope(name, status)).await;
            let err = send(&url, "mk_test").await.unwrap_err().to_string();
            assert!(
                err.starts_with(&format!("Mailkube permanent error HTTP {}", status)),
                "{}",
                err
            );
            assert!(err.contains(name), "{}", err);
        }
    }

    #[tokio::test]
    async fn throttling_is_temporary() {
        let reply = error_envelope("rate_limit_exceeded", 429);
        let (url, _) = stub(429, &[("retry-after", "12")], reply).await;
        let err = send(&url, "mk_test").await.unwrap_err().to_string();
        assert!(
            err.starts_with("Mailkube temporary error HTTP 429"),
            "{}",
            err
        );
        assert!(err.contains("rate_limit_exceeded"), "{}", err);
        assert!(
            !err.contains("permanent error") && !err.contains("550"),
            "{}",
            err
        );
    }

    #[tokio::test]
    async fn server_errors_are_temporary() {
        for status in [500, 502, 503] {
            let (url, _) = stub(status, &[], error_envelope("application_error", status)).await;
            let err = send(&url, "mk_test").await.unwrap_err().to_string();
            assert!(
                err.starts_with(&format!("Mailkube temporary error HTTP {}", status)),
                "{}",
                err
            );
            assert!(
                !err.contains("permanent error") && !err.contains("550"),
                "{}",
                err
            );
        }
    }

    #[tokio::test]
    async fn unreachable_api_is_retryable() {
        let err = send(&closed_url().await, "mk_test").await.unwrap_err();
        assert_eq!(err.to_string(), "Mailkube API request failed");
    }
}
