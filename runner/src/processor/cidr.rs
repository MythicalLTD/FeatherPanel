use sqlx::Row;

/// Normalize a CIDR prefix length from the IP pool.
///
/// `0` or out-of-range values fall back to `/24`. A real pool prefix such as
/// `/27` must be preserved — this is what cloud-init `ipconfig0` should get.
pub fn normalize_cidr(raw: Option<i32>) -> i32 {
    match raw {
        Some(v) if (1..=128).contains(&v) => v,
        _ => 24,
    }
}

/// Read `featherpanel_vm_ips.cidr` off a MySQL row.
///
/// The column is `tinyint UNSIGNED`. sqlx will not decode that as `i32`, so
/// `try_get::<i32>("cidr").unwrap_or(24)` always fell back to `/24` even when
/// the pool row stored `27`. Try the types sqlx actually produces, and treat
/// NULL as "use the /24 default".
pub fn cidr_from_mysql_row(row: &sqlx::mysql::MySqlRow) -> i32 {
    normalize_cidr(decode_optional_int(row, "cidr"))
}

/// Prefer a JSON number, but also accept a numeric string from older task meta.
pub fn cidr_from_json(value: &serde_json::Value) -> i32 {
    let raw = value
        .as_i64()
        .map(|v| v as i32)
        .or_else(|| value.as_u64().map(|v| v as i32))
        .or_else(|| value.as_str().and_then(|s| s.parse::<i32>().ok()));
    normalize_cidr(raw)
}

pub fn format_qemu_ipconfig(ip: &str, cidr: i32, gateway: &str) -> String {
    let cidr = normalize_cidr(Some(cidr));
    if gateway.is_empty() {
        format!("ip={}/{}", ip, cidr)
    } else {
        format!("ip={}/{},gw={}", ip, cidr, gateway)
    }
}

pub fn format_lxc_net(bridge: &str, ip: &str, cidr: i32, gateway: &str) -> String {
    let cidr = normalize_cidr(Some(cidr));
    if gateway.is_empty() {
        format!("name=eth0,bridge={},ip={}/{}", bridge, ip, cidr)
    } else {
        format!(
            "name=eth0,bridge={},ip={}/{},gw={}",
            bridge, ip, cidr, gateway
        )
    }
}

/// Bridge of a Proxmox network value such as "virtio=AA:BB:CC:DD:EE:FF,bridge=vmbr18,firewall=1".
pub fn bridge_from_net_config(net: &str) -> Option<String> {
    net.split(',')
        .find_map(|part| part.trim().strip_prefix("bridge="))
        .map(str::trim)
        .filter(|bridge| !bridge.is_empty())
        .map(str::to_string)
}

/// Return a Proxmox network value with its bridge replaced (or added when it has none).
pub fn replace_net_bridge(net: &str, bridge: &str) -> String {
    let mut replaced = false;
    let mut parts: Vec<String> = net
        .split(',')
        .filter(|part| !part.trim().is_empty())
        .map(|part| {
            if part.trim().starts_with("bridge=") {
                replaced = true;
                format!("bridge={}", bridge)
            } else {
                part.trim().to_string()
            }
        })
        .collect();
    if !replaced {
        parts.push(format!("bridge={}", bridge));
    }
    parts.join(",")
}

fn is_net_key(key: &str) -> bool {
    key.strip_prefix("net")
        .is_some_and(|rest| !rest.is_empty() && rest.chars().all(|c| c.is_ascii_digit()))
}

/// Bridges of every netN interface in a Proxmox VM config, sorted by key.
pub fn bridges_from_vm_config(config: &serde_json::Value) -> Vec<(String, String)> {
    let mut bridges: Vec<(String, String)> = config
        .as_object()
        .map(|object| {
            object
                .iter()
                .filter(|(key, _)| is_net_key(key))
                .filter_map(|(key, value)| {
                    value
                        .as_str()
                        .and_then(bridge_from_net_config)
                        .map(|bridge| (key.clone(), bridge))
                })
                .collect()
        })
        .unwrap_or_default();
    bridges.sort();
    bridges
}

/// Bridges saved in reinstall task meta: the "bridges" map (netN => bridge), plus the singular
/// "bridge" key for net0 when the map does not name it.
pub fn bridges_from_meta(meta: &serde_json::Value) -> Vec<(String, String)> {
    let mut bridges: Vec<(String, String)> = meta["bridges"]
        .as_object()
        .map(|object| {
            object
                .iter()
                .filter(|(key, _)| is_net_key(key))
                .filter_map(|(key, value)| {
                    value
                        .as_str()
                        .map(str::trim)
                        .filter(|bridge| !bridge.is_empty())
                        .map(|bridge| (key.clone(), bridge.to_string()))
                })
                .collect()
        })
        .unwrap_or_default();
    if !bridges.iter().any(|(key, _)| key == "net0") {
        if let Some(bridge) = meta["bridge"].as_str().map(str::trim).filter(|b| !b.is_empty()) {
            bridges.push(("net0".to_string(), bridge.to_string()));
        }
    }
    bridges.sort();
    bridges
}

/// The "bridges" task meta map (netN => bridge) for a list of bridges.
pub fn bridges_to_json(bridges: &[(String, String)]) -> serde_json::Value {
    serde_json::Value::Object(
        bridges
            .iter()
            .map(|(key, bridge)| (key.clone(), serde_json::Value::String(bridge.clone())))
            .collect(),
    )
}

fn decode_optional_int(row: &sqlx::mysql::MySqlRow, col: &str) -> Option<i32> {
    // tinyint UNSIGNED (the real column type)
    if let Ok(v) = row.try_get::<Option<u8>, _>(col) {
        return v.map(|x| x as i32);
    }
    if let Ok(v) = row.try_get::<u8, _>(col) {
        return Some(v as i32);
    }
    // After CAST(cidr AS SIGNED), or a wider integer column
    if let Ok(v) = row.try_get::<Option<i64>, _>(col) {
        return v.map(|x| x as i32);
    }
    if let Ok(v) = row.try_get::<i64, _>(col) {
        return Some(v as i32);
    }
    if let Ok(v) = row.try_get::<Option<i32>, _>(col) {
        return v;
    }
    if let Ok(v) = row.try_get::<i32, _>(col) {
        return Some(v);
    }
    if let Ok(v) = row.try_get::<Option<i8>, _>(col) {
        return v.map(|x| x as i32);
    }
    if let Ok(v) = row.try_get::<i8, _>(col) {
        return Some(v as i32);
    }
    None
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    #[test]
    fn pool_prefix_27_is_kept() {
        assert_eq!(normalize_cidr(Some(27)), 27);
        assert_eq!(
            format_qemu_ipconfig("203.0.113.2", 27, "203.0.113.1"),
            "ip=203.0.113.2/27,gw=203.0.113.1"
        );
        assert_eq!(
            format_lxc_net("vmbr0", "203.0.113.2", 27, "203.0.113.1"),
            "name=eth0,bridge=vmbr0,ip=203.0.113.2/27,gw=203.0.113.1"
        );
    }

    #[test]
    fn missing_or_invalid_cidr_defaults_to_24() {
        assert_eq!(normalize_cidr(None), 24);
        assert_eq!(normalize_cidr(Some(0)), 24);
        assert_eq!(normalize_cidr(Some(-1)), 24);
        assert_eq!(normalize_cidr(Some(129)), 24);
        assert_eq!(
            format_qemu_ipconfig("203.0.113.2", 0, ""),
            "ip=203.0.113.2/24"
        );
    }

    #[test]
    fn json_meta_accepts_number_or_string() {
        assert_eq!(cidr_from_json(&json!(27)), 27);
        assert_eq!(cidr_from_json(&json!("27")), 27);
        assert_eq!(cidr_from_json(&json!(null)), 24);
        assert_eq!(cidr_from_json(&json!({})), 24);
    }

    #[test]
    fn bridge_is_read_from_net_config() {
        assert_eq!(
            bridge_from_net_config("virtio=AA:BB:CC:DD:EE:01,bridge=vmbr18,firewall=1").as_deref(),
            Some("vmbr18")
        );
        assert_eq!(
            bridge_from_net_config("name=eth0,bridge=vmbr1,ip=10.0.0.2/24").as_deref(),
            Some("vmbr1")
        );
        assert_eq!(bridge_from_net_config("virtio=AA:BB:CC:DD:EE:01"), None);
        assert_eq!(bridge_from_net_config("virtio,mybridge=vmbr2"), None);
        assert_eq!(bridge_from_net_config("virtio,bridge="), None);
    }

    #[test]
    fn bridge_is_replaced_or_added() {
        assert_eq!(
            replace_net_bridge("virtio=AA:BB:CC:DD:EE:01,bridge=vmbr0,firewall=1", "vmbr18"),
            "virtio=AA:BB:CC:DD:EE:01,bridge=vmbr18,firewall=1"
        );
        assert_eq!(
            replace_net_bridge("virtio=AA:BB:CC:DD:EE:01", "vmbr18"),
            "virtio=AA:BB:CC:DD:EE:01,bridge=vmbr18"
        );
    }

    #[test]
    fn vm_config_bridges_only_cover_net_interfaces() {
        let config = json!({
            "net1": "virtio=AA:BB:CC:DD:EE:02,bridge=vmbr20",
            "net0": "virtio=AA:BB:CC:DD:EE:01,bridge=vmbr18",
            "net2": "virtio=AA:BB:CC:DD:EE:03",
            "netx": "bridge=vmbr1",
            "description": "bridge=vmbr9",
            "memory": 2048
        });
        assert_eq!(
            bridges_from_vm_config(&config),
            vec![
                ("net0".to_string(), "vmbr18".to_string()),
                ("net1".to_string(), "vmbr20".to_string())
            ]
        );
        assert!(bridges_from_vm_config(&json!(null)).is_empty());
    }

    #[test]
    fn meta_bridges_prefer_the_map_and_fall_back_to_the_single_key() {
        let meta = json!({"bridge": "vmbr5", "bridges": {"net0": "vmbr18", "net1": "vmbr20", "bogus": "vmbr1", "net2": ""}});
        assert_eq!(
            bridges_from_meta(&meta),
            vec![
                ("net0".to_string(), "vmbr18".to_string()),
                ("net1".to_string(), "vmbr20".to_string())
            ]
        );
        assert_eq!(
            bridges_from_meta(&json!({"bridge": "vmbr5"})),
            vec![("net0".to_string(), "vmbr5".to_string())]
        );
        assert!(bridges_from_meta(&json!({"bridges": []})).is_empty());
        assert!(bridges_from_meta(&json!({})).is_empty());
    }

    #[test]
    fn bridges_round_trip_through_task_meta() {
        let bridges = vec![
            ("net0".to_string(), "vmbr18".to_string()),
            ("net1".to_string(), "vmbr20".to_string()),
        ];
        let meta = json!({ "bridges": bridges_to_json(&bridges) });
        assert_eq!(bridges_from_meta(&meta), bridges);
    }
}
