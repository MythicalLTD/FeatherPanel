use anyhow::Result;
use redis::AsyncCommands;
use sqlx::{MySqlPool, Row};
use serde_json::{json, Value};
use tracing::{info, warn};

use crate::proxmox::{ProxmoxClient, VmType};
use crate::processor::cidr;

/// Handle the create task with state machine
pub async fn handle_create_task(
    pool: &MySqlPool,
    task_id: &str,
    task: &sqlx::mysql::MySqlRow,
    meta: &Value,
    client: &ProxmoxClient,
    node: &sqlx::mysql::MySqlRow,
    encryption_key: &str,
) -> Result<()> {
    let upid: String = task.try_get("upid").unwrap_or_default();
    
    // If there's a UPID, wait for it to complete first (handled by main loop)
    if !upid.is_empty() {
        return Ok(());
    }
    
    let step = meta["current_step"].as_str().unwrap_or("initial");
    let target_node: String = task.try_get("target_node").unwrap_or_default();
    let vmid: i32 = task.try_get("vmid").unwrap_or(0);
    let vm_type_str = meta["vm_type"].as_str().unwrap_or("qemu");
    let vm_type = VmType::from_str(vm_type_str);

    match step {
        "initial" => {
            info!("🔧 CREATE: Initiating clone operation...");
            initiate_clone(pool, task_id, task, meta, client).await?;
        }
        "resize" => {
            info!("🔧 CREATE: Checking disk resize...");
            handle_resize_step(pool, task_id, &target_node, vmid as u32, vm_type, meta, client).await?;
        }
        "config" => {
            info!("🔧 CREATE: Applying VM configuration...");
            apply_create_config(
                pool,
                task_id,
                task,
                &target_node,
                vmid as u32,
                vm_type,
                meta,
                client,
                node,
                encryption_key,
            )
            .await?;
        }
        "start" => {
            info!("🔧 CREATE: Starting VM...");
            let start_upid = client.start_vm(&target_node, vmid as u32, vm_type).await?;
            
            if !start_upid.is_empty() {
                // Update UPID and advance to finalize step
                let mut meta_mut = meta.clone();
                meta_mut["current_step"] = json!("finalize");
                
                sqlx::query("UPDATE featherpanel_vm_tasks SET upid = ?, data = ? WHERE task_id = ?")
                    .bind(&start_upid)
                    .bind(serde_json::to_string(&meta_mut)?)
                    .bind(task_id)
                    .execute(pool)
                    .await?;
                
                info!("✅ Start initiated with UPID: {}, advancing to finalize step", start_upid);
            } else {
                // Start succeeded without UPID
                finalize_create(pool, task_id, meta, node, encryption_key, vmid as u32, vm_type_str).await?;
            }
        }
        "finalize" => {
            info!("🔧 CREATE: Finalizing...");
            finalize_create(pool, task_id, meta, node, encryption_key, vmid as u32, vm_type_str).await?;
        }
        _ => {
            warn!("Unknown create step: {}", step);
        }
    }
    
    Ok(())
}

async fn initiate_clone(
    pool: &MySqlPool,
    task_id: &str,
    task: &sqlx::mysql::MySqlRow,
    meta: &Value,
    client: &ProxmoxClient,
) -> Result<()> {
    let template_vmid = meta["template_vmid"].as_i64().unwrap_or(0) as u32;
    let template_node = meta["template_node"].as_str().unwrap_or("");
    let target_node: String = task.try_get("target_node").unwrap_or_default();
    let vm_type_str = meta["vm_type"].as_str().unwrap_or("qemu");
    let storage = meta["storage"].as_str().unwrap_or("local");

    let vmid: i32 = task.try_get("vmid").unwrap_or(0);
    let max_clone_attempts = 5;
    let mut last_err: Option<String> = None;
    
    if template_vmid == 0 || vmid == 0 || target_node.is_empty() {
        anyhow::bail!("Invalid create metadata");
    }

    for attempt in 0..max_clone_attempts {
        let default_hostname = format!("vm-{}", vmid);
        let hostname = meta["hostname"].as_str().unwrap_or(&default_hostname);

        let upid_res = if vm_type_str == "qemu" {
            client
                .clone_qemu(
                    template_node,
                    template_vmid,
                    vmid as u32,
                    hostname,
                    Some(&target_node),
                )
                .await
        } else {
            client
                .clone_lxc(
                    template_node,
                    template_vmid,
                    vmid as u32,
                    hostname,
                    Some(&target_node),
                    storage,
                )
                .await
        };

        match upid_res {
            Ok(upid) => {
                // Update task with UPID and advance to resize step
                let mut meta_mut = meta.clone();
                meta_mut["current_step"] = json!("resize");

                sqlx::query("UPDATE featherpanel_vm_tasks SET upid = ?, status = 'running', data = ?, vmid = ? WHERE task_id = ?")
                    .bind(&upid)
                    .bind(serde_json::to_string(&meta_mut)?)
                    .bind(vmid)
                    .bind(task_id)
                    .execute(pool)
                    .await?;

                info!(
                    "✅ Clone initiated with UPID: {} (vmid={}, attempt {}/{}) - advancing to resize step",
                    upid,
                    vmid,
                    attempt + 1,
                    max_clone_attempts
                );
                return Ok(());
            }
            Err(e) => {
                let err_str = format!("{}", e);
                last_err = Some(err_str.clone());

                // Proxmox can fail when the cloud-init disk already exists for that vmid
                // (e.g. aborted clone). Bumping vmid without purging leaves orphan volumes.
                // Stop+purge-delete the current vmid and retry clone on the same vmid.
                let is_cloudinit_exists = err_str.contains("cloudinit.qcow2") && err_str.contains("already exists");
                if is_cloudinit_exists && attempt + 1 < max_clone_attempts {
                    warn!(
                        "⚠️ Clone failed due to existing cloud-init disk for vmid {}. Purging VM/volumes and retrying same vmid. (attempt {}/{})",
                        vmid,
                        attempt + 1,
                        max_clone_attempts
                    );
                    let vm_type = VmType::from_str(vm_type_str);
                    let _ = client.stop_vm(&target_node, vmid as u32, vm_type).await;
                    if let Ok(del_upid) = client.delete_vm(&target_node, vmid as u32, vm_type).await {
                        if !del_upid.is_empty() {
                            let _ = client.wait_task(&target_node, &del_upid, 300).await;
                        }
                    }
                    tokio::time::sleep(tokio::time::Duration::from_secs(2)).await;
                    continue;
                }

                // Proxmox can also fail if the VM config file already exists for the target vmid.
                // This can happen after earlier failed clone attempts that partially created artifacts.
                // In that case, try to stop+delete the leftover VMID and then retry.
                let is_conf_exists = err_str.contains("config file already exists")
                    || (err_str.contains("unable to create VM") && err_str.contains("config file already exists"));
                if is_conf_exists && attempt + 1 < max_clone_attempts {
                    warn!(
                        "⚠️ Clone failed due to existing VM config for vmid {}. Cleaning up Proxmox VMID and retrying. (attempt {}/{})",
                        vmid,
                        attempt + 1,
                        max_clone_attempts
                    );

                    let vm_type = VmType::from_str(vm_type_str);

                    // Best-effort stop/delete; if the VM doesn't exist, these will fail and we still retry clone.
                    let _ = client.stop_vm(&target_node, vmid as u32, vm_type).await;
                    if let Ok(del_upid) = client.delete_vm(&target_node, vmid as u32, vm_type).await {
                        if !del_upid.is_empty() {
                            let _ = client.wait_task(&target_node, &del_upid, 300).await;
                        }
                    }

                    tokio::time::sleep(tokio::time::Duration::from_secs(2)).await;
                    continue;
                }

                anyhow::bail!("{}", err_str);
            }
        }
    }

    anyhow::bail!(
        "{}",
        last_err.unwrap_or_else(|| "Clone failed after retries".to_string())
    )
}

/// True when Proxmox failed a disk resize due to a transient lock/storage timeout.
/// Safe to retry after a short settle (same class of failure as delete lock timeouts).
pub(crate) fn is_transient_proxmox_resize_error(msg: &str) -> bool {
    let m = msg.to_lowercase();
    let lock_or_timeout = m.contains("got timeout")
        || m.contains("can't lock")
        || m.contains("unable to lock")
        || m.contains("locked command timed out");
    if !lock_or_timeout {
        return false;
    }
    // Prefer matching the qemu-img resize failure users report; also catch API-level resize locks.
    m.contains("qemu-img") || m.contains("resize") || m.contains("qcow2")
}

/// Growing wait before the next resize attempt after a transient failure.
pub(crate) fn resize_retry_backoff_secs(failed_attempt: u32) -> u64 {
    // failed_attempt 1 -> 15s, 2 -> 30, 3 -> 60, 4+ -> 90s cap
    let exp = 15u64.saturating_mul(1u64 << failed_attempt.saturating_sub(1));
    exp.min(90)
}

/// Let storage settle after clone before the first resize (avoids immediate lock timeouts).
const RESIZE_POST_CLONE_SETTLE_SECS: u64 = 10;

const MAX_RESIZE_API_ATTEMPTS: u32 = 5;

async fn handle_resize_step(
    pool: &MySqlPool,
    task_id: &str,
    node: &str,
    vmid: u32,
    vm_type: VmType,
    meta: &Value,
    client: &ProxmoxClient,
) -> Result<()> {
    let requested_disk_gb = meta["disk"].as_i64().or_else(|| meta["disk_gb"].as_i64()).unwrap_or(0);
    let prior_resize_retries = meta["resize_retry"].as_u64().unwrap_or(0);

    if requested_disk_gb <= 0 {
        advance_step(pool, task_id, "config").await?;
        return Ok(());
    }

    let disk_key = if vm_type.as_str() == "qemu" {
        meta["root_disk"].as_str().unwrap_or("scsi0")
    } else {
        "rootfs"
    };

    let mut settled = prior_resize_retries > 0;

    for attempt in 1..=MAX_RESIZE_API_ATTEMPTS {
        let config = client.get_vm_config(node, vmid, vm_type).await?;
        let current_disk_gb = extract_disk_size(&config, disk_key);

        if requested_disk_gb <= current_disk_gb {
            info!("✅ Disk already {}G or larger, skipping resize", current_disk_gb);
            advance_step(pool, task_id, "config").await?;
            return Ok(());
        }

        // First attempt after a fresh clone: give storage a moment to release locks.
        if !settled {
            info!(
                "⏳ Waiting {}s after clone so storage can settle before resize...",
                RESIZE_POST_CLONE_SETTLE_SECS
            );
            tokio::time::sleep(tokio::time::Duration::from_secs(RESIZE_POST_CLONE_SETTLE_SECS)).await;
            settled = true;
        }

        info!(
            "📏 Resizing disk from {}G to {}G (attempt {}/{})",
            current_disk_gb, requested_disk_gb, attempt, MAX_RESIZE_API_ATTEMPTS
        );

        match client
            .resize_disk(
                node,
                vmid,
                vm_type,
                disk_key,
                &format!("{}G", requested_disk_gb),
            )
            .await
        {
            Ok(upid) if !upid.is_empty() => {
                // Mark that this UPID is a resize so the main loop can retry on timeout
                // without confusing it with the preceding clone UPID (also step "resize").
                let task = sqlx::query("SELECT data FROM featherpanel_vm_tasks WHERE task_id = ?")
                    .bind(task_id)
                    .fetch_one(pool)
                    .await?;
                let data_str: String = task.try_get("data").unwrap_or_else(|_| "{}".to_string());
                let mut meta_mut: Value = serde_json::from_str(&data_str)?;
                meta_mut["awaiting_resize"] = json!(true);

                sqlx::query("UPDATE featherpanel_vm_tasks SET upid = ?, data = ? WHERE task_id = ?")
                    .bind(&upid)
                    .bind(serde_json::to_string(&meta_mut)?)
                    .bind(task_id)
                    .execute(pool)
                    .await?;

                info!("✅ Resize submitted with UPID: {}", upid);
                return Ok(());
            }
            Ok(_) => {
                // Synchronous success (no UPID)
                advance_step(pool, task_id, "config").await?;
                return Ok(());
            }
            Err(e) => {
                let error_msg = format!("{}", e);
                if attempt < MAX_RESIZE_API_ATTEMPTS
                    && is_transient_proxmox_resize_error(&error_msg)
                {
                    let wait = resize_retry_backoff_secs(attempt);
                    warn!(
                        "⚠️ Resize request for VM {} failed (attempt {}/{}): {}. Waiting {}s before retry...",
                        vmid, attempt, MAX_RESIZE_API_ATTEMPTS, error_msg, wait
                    );
                    tokio::time::sleep(tokio::time::Duration::from_secs(wait)).await;
                    continue;
                }
                return Err(e);
            }
        }
    }

    anyhow::bail!(
        "Disk resize failed after {} attempts. On the Proxmox node, try: pvesm set <storage> --preallocation off (e.g. pvesm set raid1 --preallocation off)",
        MAX_RESIZE_API_ATTEMPTS
    )
}

async fn apply_create_config(
    pool: &MySqlPool,
    task_id: &str,
    task: &sqlx::mysql::MySqlRow,
    node: &str,
    vmid: u32,
    vm_type: VmType,
    meta: &Value,
    client: &ProxmoxClient,
    vm_node_row: &sqlx::mysql::MySqlRow,
    encryption_key: &str,
) -> Result<()> {
    let user_uuid: String = task.try_get("user_uuid").unwrap_or_default();
    let default_hostname = format!("vm-{}", vmid);
    let hostname = meta["hostname"].as_str().unwrap_or(&default_hostname);
    
    // Get IP info
    let ip_id = meta["vm_ip_id"].as_i64().unwrap_or(0);
    // CAST cidr to SIGNED so sqlx can also decode the tinyint UNSIGNED column as i64.
    // cidr_from_mysql_row still accepts the native tinyint type if CAST is stripped.
    let ip_row = sqlx::query(
        "SELECT ip, CAST(cidr AS SIGNED) AS cidr, gateway, assignment_mode FROM featherpanel_vm_ips WHERE id = ?",
    )
        .bind(ip_id)
        .fetch_optional(pool)
        .await?;
    
    let ip_row = ip_row.ok_or_else(|| anyhow::anyhow!("IP not found"))?;
    let ip: String = ip_row.try_get("ip")?;
    let cidr: i32 = cidr::cidr_from_mysql_row(&ip_row);
    let gateway: String = ip_row.try_get("gateway").unwrap_or_default();
    let assignment_mode: String = ip_row
        .try_get("assignment_mode")
        .unwrap_or_else(|_| "static".to_string());
    let use_dhcp = assignment_mode == "dhcp" || crate::feathertail::meta_uses_dhcp(meta);
    
    let memory = meta["memory"].as_i64().unwrap_or(512);
    let cpus = meta["cpus"].as_i64().unwrap_or(1);
    let cores = meta["cores"].as_i64().unwrap_or(1);
    let on_boot = meta["on_boot"].as_bool().unwrap_or(false);
    let bridge = meta["bridge"].as_str().unwrap_or("vmbr0");
    
    let config = if vm_type.as_str() == "qemu" {
        let ci_user = meta["ci_user"].as_str().unwrap_or("debian");
        let ci_password = meta["ci_password"].as_str().unwrap_or("changeme");
        let ipconfig = if use_dhcp {
            "ip=dhcp".to_string()
        } else {
            cidr::format_qemu_ipconfig(&ip, cidr, &gateway)
        };
        
        json!({
            "memory": memory,
            "sockets": cpus,
            "cores": cores,
            "nameserver": "1.1.1.1 8.8.8.8",
            "ipconfig0": ipconfig,
            "onboot": if on_boot { 1 } else { 0 },
            "boot": "order=scsi0",
            "ciuser": ci_user,
            "cipassword": ci_password,
            "tags": "FeatherPanel-Managed",
            "description": format!("FeatherPanel Managed VM | IP: {} | Hostname: {} | User: {} | Created: {}", 
                ip, hostname, user_uuid, chrono::Utc::now().format("%Y-%m-%d %H:%M:%S"))
        })
    } else {
        // LXC: DHCP assignment is unsupported (FeatherTail MAC resolve is QEMU-only).
        let net0 = cidr::format_lxc_net(bridge, &ip, cidr, &gateway);
        
        json!({
            "memory": memory,
            "cores": cpus * cores,
            "nameserver": "1.1.1.1 8.8.8.8",
            "net0": net0,
            "onboot": if on_boot { 1 } else { 0 },
            "tags": "FeatherPanel-Managed",
            "description": format!("FeatherPanel Managed VM | IP: {} | Hostname: {} | User: {} | Created: {}", 
                ip, hostname, user_uuid, chrono::Utc::now().format("%Y-%m-%d %H:%M:%S"))
        })
    };
    
    client.set_vm_config(node, vmid, vm_type, &config).await?;
    
    // Create database record + multi-NIC junction rows
    let instance_id =
        create_vm_instance_record(pool, task, meta, vmid, node, &ip, &gateway, hostname).await?;
    sync_instance_networks(pool, instance_id, meta, bridge).await?;

    // Register FeatherTail static DHCP lease(s) now that the QEMU MAC exists.
    if use_dhcp && vm_type.as_str() == "qemu" {
        match crate::feathertail::load_creds_from_node(vm_node_row, encryption_key) {
            Ok(Some(creds)) => {
                crate::feathertail::assign_lease(&creds, vmid, hostname, &ip, &gateway, cidr)
                    .await
                    .map_err(|e| anyhow::anyhow!("FeatherTail DHCP lease assign failed: {e}"))?;
            }
            Ok(None) => {
                return Err(anyhow::anyhow!(
                    "DHCP IP selected but FeatherTail is not enabled on this VDS node"
                ));
            }
            Err(e) => {
                return Err(anyhow::anyhow!("FeatherTail credentials: {e}"));
            }
        }
    }
    
    // Move to start step
    advance_step(pool, task_id, "start").await?;
    Ok(())
}

async fn sync_instance_networks(
    pool: &MySqlPool,
    instance_id: i64,
    meta: &Value,
    default_bridge: &str,
) -> Result<()> {
    let Some(networks) = meta["networks"].as_array() else {
        // Primary-only create: still record net0 if we have vm_ip_id.
        let vm_ip_id = meta["vm_ip_id"].as_i64().unwrap_or(0);
        if vm_ip_id > 0 {
            let _ = sqlx::query("DELETE FROM featherpanel_vm_instance_ips WHERE vm_instance_id = ?")
                .bind(instance_id)
                .execute(pool)
                .await;
            sqlx::query(
                "INSERT INTO featherpanel_vm_instance_ips
                 (vm_instance_id, vm_ip_id, network_key, bridge, interface_name, is_primary, sort_order)
                 VALUES (?, ?, 'net0', ?, 'eth0', 1, 0)",
            )
            .bind(instance_id)
            .bind(vm_ip_id)
            .bind(default_bridge)
            .execute(pool)
            .await?;
        }
        return Ok(());
    };

    let _ = sqlx::query("DELETE FROM featherpanel_vm_instance_ips WHERE vm_instance_id = ?")
        .bind(instance_id)
        .execute(pool)
        .await;

    for (index, network) in networks.iter().enumerate() {
        let vm_ip_id = network["vm_ip_id"].as_i64().unwrap_or(0);
        if vm_ip_id <= 0 {
            continue;
        }
        let key = network["key"].as_str().unwrap_or("net0");
        let bridge = network["bridge"].as_str().unwrap_or(default_bridge);
        let iface = network["interface_name"]
            .as_str()
            .map(|s| s.to_string())
            .unwrap_or_else(|| format!("eth{}", index));
        let is_primary = network["is_primary"].as_bool().unwrap_or(index == 0);
        let sort_order = network["sort_order"].as_i64().unwrap_or(index as i64);

        sqlx::query(
            "INSERT INTO featherpanel_vm_instance_ips
             (vm_instance_id, vm_ip_id, network_key, bridge, interface_name, is_primary, sort_order)
             VALUES (?, ?, ?, ?, ?, ?, ?)",
        )
        .bind(instance_id)
        .bind(vm_ip_id)
        .bind(key)
        .bind(bridge)
        .bind(iface)
        .bind(if is_primary { 1 } else { 0 })
        .bind(sort_order)
        .execute(pool)
        .await?;
    }

    Ok(())
}

async fn create_vm_instance_record(
    pool: &MySqlPool,
    task: &sqlx::mysql::MySqlRow,
    meta: &Value,
    vmid: u32,
    node: &str,
    ip: &str,
    gateway: &str,
    hostname: &str,
) -> Result<i64> {
    let vm_node_id: i32 = task.try_get("vm_node_id")?;
    let user_uuid: String = task.try_get("user_uuid")?;
    let vm_type = meta["vm_type"].as_str().unwrap_or("qemu");
    let plan_id = meta["plan_id"].as_i64();
    let template_id = meta["template_id"].as_i64();
    let vm_ip_id = meta["vm_ip_id"].as_i64().unwrap_or(0);
    let memory = meta["memory"].as_i64().unwrap_or(512);
    let cpus = meta["cpus"].as_i64().unwrap_or(1);
    let cores = meta["cores"].as_i64().unwrap_or(1);
    let disk_gb = meta["disk"].as_i64().unwrap_or(10);
    let backup_limit = meta["backup_limit"].as_i64().unwrap_or(5);
    let on_boot = meta["on_boot"].as_bool().unwrap_or(false);
    let notes = meta["notes"].as_str();
    // Set by billing systems so they can find the VM they ordered.
    let external_id = meta["external_id"]
        .as_str()
        .map(str::trim)
        .filter(|value| !value.is_empty());
    
    let result = sqlx::query(
        "INSERT INTO featherpanel_vm_instances 
        (vmid, vm_node_id, user_uuid, pve_node, plan_id, template_id, vm_type, hostname, status, 
         ip_address, gateway, vm_ip_id, notes, backup_limit, memory, cpus, cores, disk_gb, on_boot, external_id)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'stopped', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    )
    .bind(vmid)
    .bind(vm_node_id)
    .bind(&user_uuid)
    .bind(node)
    .bind(plan_id)
    .bind(template_id)
    .bind(vm_type)
    .bind(hostname)
    .bind(ip)
    .bind(if gateway.is_empty() { None } else { Some(gateway) })
    .bind(vm_ip_id)
    .bind(notes)
    .bind(backup_limit)
    .bind(memory)
    .bind(cpus)
    .bind(cores)
    .bind(disk_gb)
    .bind(if on_boot { 1 } else { 0 })
    .bind(external_id)
    .execute(pool)
    .await?;
    
    let instance_id = result.last_insert_id() as i64;
    info!("✅ Created VM instance record: {}", instance_id);
    
    // Update task meta with instance_id
    let task_id: String = task.try_get("task_id")?;
    let mut meta_mut = meta.clone();
    meta_mut["instance_id"] = json!(instance_id);
    
    sqlx::query("UPDATE featherpanel_vm_tasks SET data = ? WHERE task_id = ?")
        .bind(serde_json::to_string(&meta_mut)?)
        .bind(&task_id)
        .execute(pool)
        .await?;
    
    Ok(instance_id)
}

async fn finalize_create(
    pool: &MySqlPool,
    task_id: &str,
    meta: &Value,
    vm_node_row: &sqlx::mysql::MySqlRow,
    encryption_key: &str,
    vmid: u32,
    vm_type: &str,
) -> Result<()> {
    if let Some(instance_id) = meta["instance_id"].as_i64() {
        sqlx::query("UPDATE featherpanel_vm_instances SET status = 'running' WHERE id = ?")
            .bind(instance_id)
            .execute(pool)
            .await?;
        
        // Queue email notification for VM creation
        if let Err(e) = queue_vm_created_email(pool, instance_id, meta).await {
            tracing::warn!("⚠️ Failed to queue VM created email: {}", e);
        }
    }

    // Optional LXC root password via FeatherTail (container must be running).
    if vm_type == "lxc" && meta["feathertail_enabled"].as_bool().unwrap_or(false) {
        let password = meta["ci_password"]
            .as_str()
            .or_else(|| meta["lxc_root_password"].as_str())
            .unwrap_or("")
            .trim();
        if !password.is_empty() && vmid > 0 {
            match crate::feathertail::load_creds_from_node(vm_node_row, encryption_key) {
                Ok(Some(creds)) => {
                    if let Err(e) =
                        crate::feathertail::set_lxc_root_password(&creds, vmid, password).await
                    {
                        crate::feathertail::warn_lease_err("set LXC root password", e);
                    }
                }
                Ok(None) => {}
                Err(e) => crate::feathertail::warn_lease_err("load creds for LXC password", e),
            }
        }
    }
    
    sqlx::query("UPDATE featherpanel_vm_tasks SET status = 'completed' WHERE task_id = ?")
        .bind(task_id)
        .execute(pool)
        .await?;
    
    info!("✅ CREATE task completed successfully");
    Ok(())
}

fn extract_disk_size(config: &Value, disk_key: &str) -> i64 {
    if let Some(disk_value) = config[disk_key].as_str() {
        if let Some(caps) = regex::Regex::new(r"size=(\d+)([GgMmTt])?")
            .ok()
            .and_then(|re| re.captures(disk_value))
        {
            let num: i64 = caps.get(1).and_then(|m| m.as_str().parse().ok()).unwrap_or(0);
            let unit = caps.get(2).map(|m| m.as_str().to_lowercase()).unwrap_or_else(|| "g".to_string());
            
            return match unit.as_str() {
                "m" => (num as f64 / 1024.0).ceil() as i64,
                "t" => num * 1024,
                _ => num,
            };
        }
    }
    0
}

async fn advance_step(pool: &MySqlPool, task_id: &str, next_step: &str) -> Result<()> {
    // Get current task data
    let task = sqlx::query("SELECT data FROM featherpanel_vm_tasks WHERE task_id = ?")
        .bind(task_id)
        .fetch_one(pool)
        .await?;
    
    let data_str: String = task.try_get("data").unwrap_or_else(|_| "{}".to_string());
    let mut meta: Value = serde_json::from_str(&data_str)?;
    meta["current_step"] = json!(next_step);
    
    sqlx::query("UPDATE featherpanel_vm_tasks SET data = ?, upid = '' WHERE task_id = ?")
        .bind(serde_json::to_string(&meta)?)
        .bind(task_id)
        .execute(pool)
        .await?;
    
    info!("➡️  Advanced to step: {}", next_step);
    Ok(())
}

pub async fn handle_reinstall_task(
    pool: &MySqlPool,
    task_id: &str,
    task: &sqlx::mysql::MySqlRow,
    meta: &Value,
    client: &ProxmoxClient,
) -> Result<()> {
    let upid: String = task.try_get("upid").unwrap_or_default();
    
    // If there's a UPID, wait for it to complete first (handled by main loop)
    if !upid.is_empty() {
        return Ok(());
    }
    
    let step = meta["current_step"].as_str().unwrap_or("initial");
    let target_node: String = task.try_get("target_node").unwrap_or_default();
    let vmid: i32 = task.try_get("vmid").unwrap_or(0);
    let vm_type_str = meta["vm_type"].as_str().unwrap_or("qemu");
    let vm_type = VmType::from_str(vm_type_str);
    let instance_id = meta["instance_id"].as_i64().unwrap_or(0);

    // Validate critical data exists
    if instance_id == 0 {
        anyhow::bail!("Missing instance_id - cannot proceed with reinstall");
    }

    match step {
        "initial" => {
            info!("🔧 REINSTALL: Initiating clone operation...");
            
            // Store old_vmid before we start (fail-safe)
            if meta["old_vmid"].is_null() {
                let mut meta_mut = meta.clone();
                meta_mut["old_vmid"] = json!(vmid);
                sqlx::query("UPDATE featherpanel_vm_tasks SET data = ? WHERE task_id = ?")
                    .bind(serde_json::to_string(&meta_mut)?)
                    .bind(task_id)
                    .execute(pool)
                    .await?;
                info!("✅ Stored old_vmid {} as fail-safe", vmid);
                return Ok(());
            }
            
            initiate_clone(pool, task_id, task, meta, client).await?;
        }
        "resize" => {
            info!("🔧 REINSTALL: Checking disk resize...");
            handle_resize_step(pool, task_id, &target_node, vmid as u32, vm_type, meta, client).await?;
        }
        "config" => {
            info!("🔧 REINSTALL: Applying VM configuration...");
            apply_reinstall_config(pool, task_id, task, &target_node, vmid as u32, vm_type, meta, client).await?;
        }
        "backups" => {
            info!("🔧 REINSTALL: Deleting old backups...");
            delete_instance_backups(pool, meta, client, &target_node).await?;
            advance_step(pool, task_id, "cleanup").await?;
        }
        "cleanup" => {
            info!("🔧 REINSTALL: Cleaning up old VM...");
            cleanup_old_vm(pool, task_id, meta, client, &target_node, vm_type).await?;
        }
        "update_db" => {
            info!("🔧 REINSTALL: Updating database records...");
            update_reinstall_db(pool, task_id, task, meta, &target_node, vmid).await?;
        }
        "start" => {
            info!("🔧 REINSTALL: Starting VM...");
            let start_upid = client.start_vm(&target_node, vmid as u32, vm_type).await?;
            
            if !start_upid.is_empty() {
                // Update UPID and advance to finalize step
                let mut meta_mut = meta.clone();
                meta_mut["current_step"] = json!("finalize");
                
                sqlx::query("UPDATE featherpanel_vm_tasks SET upid = ?, data = ? WHERE task_id = ?")
                    .bind(&start_upid)
                    .bind(serde_json::to_string(&meta_mut)?)
                    .bind(task_id)
                    .execute(pool)
                    .await?;
                
                info!("✅ Start initiated with UPID: {}, advancing to finalize step", start_upid);
            } else {
                // Start succeeded without UPID
                finalize_reinstall(pool, task_id, meta).await?;
            }
        }
        "finalize" => {
            info!("🔧 REINSTALL: Finalizing...");
            finalize_reinstall(pool, task_id, meta).await?;
        }
        _ => {
            warn!("Unknown reinstall step: {}", step);
        }
    }
    
    Ok(())
}

/// Bridges the reinstalled VM must keep, per network interface (netN => bridge).
///
/// Taken from the task meta; tasks queued before bridges were recorded fall back to the VM being
/// replaced, which still exists until the cleanup step.
async fn saved_reinstall_bridges(
    meta: &Value,
    client: &ProxmoxClient,
    node: &str,
    vm_type: VmType,
) -> Vec<(String, String)> {
    let saved = cidr::bridges_from_meta(meta);
    if !saved.is_empty() {
        return saved;
    }
    let old_vmid = meta["old_vmid"].as_u64().unwrap_or(0) as u32;
    if old_vmid == 0 {
        return saved;
    }
    match client.get_vm_config(node, old_vmid, vm_type).await {
        Ok(config) => cidr::bridges_from_vm_config(&config),
        Err(e) => {
            warn!("Could not read the bridges of VM {} before reinstall: {}", old_vmid, e);
            saved
        }
    }
}

/// Store the bridges a reinstall resolved in the task meta ("bridges": netN => bridge).
async fn remember_reinstall_bridges(
    pool: &MySqlPool,
    task_id: &str,
    bridges: &[(String, String)],
) -> Result<()> {
    let task = sqlx::query("SELECT data FROM featherpanel_vm_tasks WHERE task_id = ?")
        .bind(task_id)
        .fetch_one(pool)
        .await?;
    let data_str: String = task.try_get("data").unwrap_or_else(|_| "{}".to_string());
    let mut meta: Value = serde_json::from_str(&data_str)?;
    meta["bridges"] = cidr::bridges_to_json(bridges);
    sqlx::query("UPDATE featherpanel_vm_tasks SET data = ? WHERE task_id = ?")
        .bind(serde_json::to_string(&meta)?)
        .bind(task_id)
        .execute(pool)
        .await?;
    Ok(())
}

async fn apply_reinstall_config(
    pool: &MySqlPool,
    task_id: &str,
    task: &sqlx::mysql::MySqlRow,
    node: &str,
    vmid: u32,
    vm_type: VmType,
    meta: &Value,
    client: &ProxmoxClient,
) -> Result<()> {
    let user_uuid: String = task.try_get("user_uuid").unwrap_or_default();
    let default_hostname = format!("vm-{}", vmid);
    let hostname = meta["hostname"].as_str().unwrap_or(&default_hostname);
    
    let ip_address = meta["ip_address"].as_str().unwrap_or("");
    let ip_cidr = cidr::cidr_from_json(&meta["ip_cidr"]);
    let gateway = meta["gateway"].as_str().unwrap_or("");
    let memory = meta["memory"].as_i64().unwrap_or(512);
    let cpus = meta["cpus"].as_i64().unwrap_or(1);
    let cores = meta["cores"].as_i64().unwrap_or(1);
    
    let bridges = saved_reinstall_bridges(meta, client, node, vm_type).await;
    let cloned_config = match client.get_vm_config(node, vmid, vm_type).await {
        Ok(config) => config,
        Err(e) => {
            warn!("Could not read the cloned VM {} config: {}", vmid, e);
            Value::Null
        }
    };

    let mut config = if vm_type.as_str() == "qemu" {
        let ci_user = meta["ci_user"].as_str().unwrap_or("debian");
        let ci_password = meta["ci_password"].as_str().unwrap_or("changeme");
        let root_disk = meta["root_disk"].as_str().unwrap_or("scsi0");
        let ipconfig = cidr::format_qemu_ipconfig(ip_address, ip_cidr, gateway);
        
        json!({
            "memory": memory,
            "sockets": cpus,
            "cores": cores,
            "nameserver": "1.1.1.1 8.8.8.8",
            "ipconfig0": ipconfig,
            "boot": format!("order={}", root_disk),
            "ciuser": ci_user,
            "cipassword": ci_password,
            "tags": "FeatherPanel-Managed",
            "description": format!("FeatherPanel Managed VM (Reinstalled) | IP: {} | Hostname: {} | User: {} | Reinstalled: {}", 
                ip_address, hostname, user_uuid, chrono::Utc::now().format("%Y-%m-%d %H:%M:%S"))
        })
    } else {
        // Keep the bridge of the VM being replaced; the cloned container's own bridge and vmbr0 are fallbacks.
        let bridge = bridges
            .iter()
            .find(|(key, _)| key == "net0")
            .map(|(_, bridge)| bridge.clone())
            .or_else(|| {
                cloned_config["net0"]
                    .as_str()
                    .and_then(cidr::bridge_from_net_config)
            })
            .unwrap_or_else(|| "vmbr0".to_string());
        let net0 = cidr::format_lxc_net(&bridge, ip_address, ip_cidr, gateway);
        
        json!({
            "memory": memory,
            "cores": cpus * cores,
            "nameserver": "1.1.1.1 8.8.8.8",
            "net0": net0,
            "onboot": 0,
            "tags": "FeatherPanel-Managed",
            "description": format!("FeatherPanel Managed VM (Reinstalled) | IP: {} | Hostname: {} | User: {} | Reinstalled: {}", 
                ip_address, hostname, user_uuid, chrono::Utc::now().format("%Y-%m-%d %H:%M:%S"))
        })
    };
    
    if vm_type.as_str() == "qemu" {
        // Point each cloned interface at the bridge the replaced VM used; the interface itself
        // (model, MAC) stays as cloned.
        for (key, bridge) in &bridges {
            if let Some(current) = cloned_config[key.as_str()].as_str() {
                config[key.as_str()] = json!(cidr::replace_net_bridge(current, bridge));
            }
        }
    }

    client.set_vm_config(node, vmid, vm_type, &config).await?;

    // Bridges read from the old VM (older tasks) are written to the task meta, so the
    // update_db step records the same bridges the VM now uses.
    if cidr::bridges_from_meta(meta).is_empty() && !bridges.is_empty() {
        remember_reinstall_bridges(pool, task_id, &bridges).await?;
    }
    
    // Move to backups step
    advance_step(pool, task_id, "backups").await?;
    Ok(())
}

async fn delete_instance_backups(
    pool: &MySqlPool,
    meta: &Value,
    client: &ProxmoxClient,
    node: &str,
) -> Result<()> {
    let instance_id = meta["instance_id"].as_i64().unwrap_or(0);
    
    if instance_id > 0 {
        let backups = sqlx::query("SELECT id, volid FROM featherpanel_vm_instance_backups WHERE vm_instance_id = ?")
            .bind(instance_id)
            .fetch_all(pool)
            .await?;
        
        for backup in &backups {
            let backup_id: i64 = backup.try_get("id").unwrap_or(0);
            let volid: String = backup.try_get("volid").unwrap_or_default();
            
            if !volid.is_empty() {
                info!("🗑️ Deleting backup: {}", volid);
                let storage = volid.split(':').next().unwrap_or("");
                if !storage.is_empty() {
                    let path = format!("/nodes/{}/storage/{}/content/{}", node, storage, urlencoding::encode(&volid));
                    let _ = client.delete(&path).await;
                }
            }
            
            let _ = sqlx::query("DELETE FROM featherpanel_vm_instance_backups WHERE id = ?")
                .bind(backup_id)
                .execute(pool)
                .await;
        }
        
        if !backups.is_empty() {
            info!("✅ Deleted {} backup(s)", backups.len());
        }
    }
    
    Ok(())
}

/// True when Proxmox failed due to a transient lock/timeout (safe to retry after delay).
fn is_transient_proxmox_vm_delete_error(msg: &str) -> bool {
    let m = msg.to_lowercase();
    m.contains("can't lock")
        || m.contains("got timeout")
        || m.contains("unable to lock")
        || m.contains("vm is locked")
        || m.contains("qemu is busy")
        || m.contains("container is running")
}

/// After Proxmox reports stopped, qemu-server may still hold `lock-<vmid>.conf` briefly.
const VM_POST_STOP_SETTLE_SECS: u64 = 20;

/// Growing wait before the next delete attempt after a transient failure (caps total stall).
fn delete_retry_backoff_secs(failed_attempt: u32) -> u64 {
    // failed_attempt 1 -> 20s, 2 -> 40, 3 -> 80, 4+ -> 120s cap
    let exp = 20u64.saturating_mul(1u64 << failed_attempt.saturating_sub(1));
    exp.min(120)
}

/// Seconds to wait for the destroy UPID (large disks can be slow; lock retries need headroom).
const VM_DELETE_TASK_WAIT_SECS: u64 = 600;

/// Wait for `qmstop` / `pct stop` UPID (slow guests or lock contention).
const VM_STOP_TASK_WAIT_SECS: u64 = 600;

const MAX_STOP_COMMAND_ATTEMPTS: u32 = 5;

async fn ensure_vm_stopped(
    client: &ProxmoxClient,
    node: &str,
    vmid: u32,
    vm_type: VmType,
) -> Result<()> {
    match client.get_vm_power_state(node, vmid, vm_type).await {
        Ok(state) if state == "stopped" => {
            info!("ℹ️ Old VM {} is already stopped", vmid);
            return Ok(());
        }
        Ok(_) => {}
        Err(e) => {
            let error_msg = format!("{}", e);
            if error_msg.contains("404")
                || error_msg.contains("not exist")
                || error_msg.contains("not found")
            {
                info!("ℹ️ Old VM {} no longer exists", vmid);
                return Ok(());
            }
        }
    }

    for attempt in 1..=MAX_STOP_COMMAND_ATTEMPTS {
        match client.stop_vm(node, vmid, vm_type).await {
            Ok(stop_upid) => {
                if stop_upid.is_empty() {
                    break;
                }
                match client
                    .wait_task(node, &stop_upid, VM_STOP_TASK_WAIT_SECS)
                    .await
                {
                    Ok(()) => {
                        break;
                    }
                    Err(e) => {
                        let error_msg = format!("{}", e);
                        if attempt < MAX_STOP_COMMAND_ATTEMPTS
                            && is_transient_proxmox_vm_delete_error(&error_msg)
                        {
                            warn!(
                                "⚠️ Stop task for VM {} failed (attempt {}/{}): {}. Backing off and retrying stop...",
                                vmid,
                                attempt,
                                MAX_STOP_COMMAND_ATTEMPTS,
                                error_msg
                            );
                            tokio::time::sleep(tokio::time::Duration::from_secs(
                                delete_retry_backoff_secs(attempt),
                            ))
                            .await;
                            continue;
                        }
                        return Err(e);
                    }
                }
            }
            Err(e) => {
                let error_msg = format!("{}", e);
                if error_msg.contains("not running") || error_msg.contains("already stopped") {
                    break;
                }
                if attempt < MAX_STOP_COMMAND_ATTEMPTS
                    && is_transient_proxmox_vm_delete_error(&error_msg)
                {
                    warn!(
                        "⚠️ Stop request for VM {} failed (attempt {}/{}): {}. Retrying...",
                        vmid,
                        attempt,
                        MAX_STOP_COMMAND_ATTEMPTS,
                        error_msg
                    );
                    tokio::time::sleep(tokio::time::Duration::from_secs(delete_retry_backoff_secs(
                        attempt,
                    )))
                    .await;
                    continue;
                }
                return Err(e);
            }
        }
    }

    for _ in 0..60 {
        match client.get_vm_power_state(node, vmid, vm_type).await {
            Ok(state) if state == "stopped" => {
                info!("✅ Old VM {} stopped", vmid);
                return Ok(());
            }
            Ok(_) => {
                tokio::time::sleep(tokio::time::Duration::from_secs(2)).await;
            }
            Err(e) => {
                let error_msg = format!("{}", e);
                if error_msg.contains("404")
                    || error_msg.contains("not exist")
                    || error_msg.contains("not found")
                {
                    info!("ℹ️ Old VM {} no longer exists", vmid);
                    return Ok(());
                }
                return Err(e);
            }
        }
    }

    anyhow::bail!("Timed out waiting for old VM {} to stop", vmid)
}

async fn cleanup_old_vm(
    pool: &MySqlPool,
    task_id: &str,
    meta: &Value,
    client: &ProxmoxClient,
    node: &str,
    vm_type: VmType,
) -> Result<()> {
    let old_vmid = meta["old_vmid"].as_i64().unwrap_or(0) as u32;
    let new_vmid = meta["vmid"].as_i64().or_else(|| meta["template_vmid"].as_i64()).unwrap_or(0) as u32;
    
    // Safety check: Don't delete if vmids are the same or invalid
    if old_vmid == 0 {
        warn!("⚠️ No old_vmid found, skipping cleanup");
        advance_step(pool, task_id, "update_db").await?;
        return Ok(());
    }
    
    if old_vmid == new_vmid {
        warn!("⚠️ old_vmid equals new_vmid ({}), skipping cleanup to prevent data loss", old_vmid);
        advance_step(pool, task_id, "update_db").await?;
        return Ok(());
    }
    
    info!("🗑️ Stopping and deleting old VM {}...", old_vmid);

    ensure_vm_stopped(client, node, old_vmid, vm_type).await?;
    info!(
        "⏳ Waiting {}s after stop so Proxmox can release qemu-server locks before destroy...",
        VM_POST_STOP_SETTLE_SECS
    );
    tokio::time::sleep(tokio::time::Duration::from_secs(VM_POST_STOP_SETTLE_SECS)).await;

    const MAX_DELETE_ATTEMPTS: u32 = 8;
    let mut deleted = false;
    for attempt in 1..=MAX_DELETE_ATTEMPTS {
        match client.delete_vm(node, old_vmid, vm_type).await {
            Ok(delete_upid) => {
                if delete_upid.is_empty() {
                    info!("✅ Old VM {} deleted", old_vmid);
                    deleted = true;
                    break;
                }
                match client
                    .wait_task(node, &delete_upid, VM_DELETE_TASK_WAIT_SECS)
                    .await
                {
                    Ok(()) => {
                        info!("✅ Old VM {} deleted", old_vmid);
                        deleted = true;
                        break;
                    }
                    Err(e) => {
                        let error_msg = format!("{}", e);
                        if attempt < MAX_DELETE_ATTEMPTS
                            && is_transient_proxmox_vm_delete_error(&error_msg)
                        {
                            let wait = delete_retry_backoff_secs(attempt);
                            warn!(
                                "⚠️ Delete task for VM {} failed (attempt {}/{}): {}. Waiting {}s, re-syncing stop, retrying...",
                                old_vmid,
                                attempt,
                                MAX_DELETE_ATTEMPTS,
                                error_msg,
                                wait
                            );
                            tokio::time::sleep(tokio::time::Duration::from_secs(wait)).await;
                            ensure_vm_stopped(client, node, old_vmid, vm_type).await?;
                            tokio::time::sleep(tokio::time::Duration::from_secs(
                                VM_POST_STOP_SETTLE_SECS,
                            ))
                            .await;
                            continue;
                        }
                        return Err(e);
                    }
                }
            }
            Err(e) => {
                let error_msg = format!("{}", e);
                if attempt < MAX_DELETE_ATTEMPTS && is_transient_proxmox_vm_delete_error(&error_msg)
                {
                    let wait = delete_retry_backoff_secs(attempt);
                    warn!(
                        "⚠️ Delete request for VM {} failed (attempt {}/{}): {}. Waiting {}s, retrying...",
                        old_vmid,
                        attempt,
                        MAX_DELETE_ATTEMPTS,
                        error_msg,
                        wait
                    );
                    tokio::time::sleep(tokio::time::Duration::from_secs(wait)).await;
                    ensure_vm_stopped(client, node, old_vmid, vm_type).await?;
                    tokio::time::sleep(tokio::time::Duration::from_secs(VM_POST_STOP_SETTLE_SECS))
                        .await;
                    continue;
                }

                return Err(e);
            }
        }
    }

    if !deleted {
        anyhow::bail!("Failed to delete old VM {} after retries", old_vmid);
    }

    advance_step(pool, task_id, "update_db").await?;
    Ok(())
}

async fn update_reinstall_db(
    pool: &MySqlPool,
    task_id: &str,
    _task: &sqlx::mysql::MySqlRow,
    meta: &Value,
    node: &str,
    vmid: i32,
) -> Result<()> {
    let instance_id = meta["instance_id"].as_i64().unwrap_or(0);
    
    if instance_id > 0 {
        let existing_row = sqlx::query("SELECT notes FROM featherpanel_vm_instances WHERE id = ?")
            .bind(instance_id)
            .fetch_optional(pool)
            .await?;

        let mut notes_json = existing_row
            .as_ref()
            .and_then(|row| row.try_get::<Option<String>, _>("notes").ok().flatten())
            .and_then(|notes| serde_json::from_str::<Value>(&notes).ok())
            .and_then(|value| value.as_object().cloned())
            .unwrap_or_default();

        if let Some(ci_user) = meta["ci_user"].as_str().filter(|value| !value.trim().is_empty()) {
            notes_json.insert("ci_user".to_string(), json!(ci_user));
        }
        if let Some(ci_password) = meta["ci_password"].as_str().filter(|value| !value.trim().is_empty()) {
            notes_json.insert("ci_password".to_string(), json!(ci_password));
        }

        let notes_value = if notes_json.is_empty() {
            None
        } else {
            Some(Value::Object(notes_json).to_string())
        };

        sqlx::query("UPDATE featherpanel_vm_instances SET vmid = ?, pve_node = ?, status = 'stopped', notes = ? WHERE id = ?")
            .bind(vmid)
            .bind(node)
            .bind(notes_value)
            .bind(instance_id)
            .execute(pool)
            .await?;
        
        info!("✅ Updated VM instance {} with new vmid {}", instance_id, vmid);

        for (network_key, bridge) in cidr::bridges_from_meta(meta) {
            sqlx::query(
                "UPDATE featherpanel_vm_instance_ips SET bridge = ? WHERE vm_instance_id = ? AND network_key = ?",
            )
            .bind(bridge)
            .bind(instance_id)
            .bind(network_key)
            .execute(pool)
            .await?;
        }
    }
    
    advance_step(pool, task_id, "start").await?;
    Ok(())
}

async fn finalize_reinstall(pool: &MySqlPool, task_id: &str, meta: &Value) -> Result<()> {
    if let Some(instance_id) = meta["instance_id"].as_i64() {
        sqlx::query("UPDATE featherpanel_vm_instances SET status = 'running' WHERE id = ?")
            .bind(instance_id)
            .execute(pool)
            .await?;
        
        // Queue email notification for VM reinstall completion
        if let Err(e) = queue_vm_reinstall_email(pool, instance_id, meta).await {
            tracing::warn!("⚠️ Failed to queue VM reinstall email: {}", e);
        }
    }
    
    sqlx::query("UPDATE featherpanel_vm_tasks SET status = 'completed' WHERE task_id = ?")
        .bind(task_id)
        .execute(pool)
        .await?;
    
    info!("✅ REINSTALL task completed successfully");
    Ok(())
}

async fn queue_vm_created_email(pool: &MySqlPool, instance_id: i64, meta: &Value) -> Result<()> {
    send_vm_email(pool, instance_id, meta, "vm_created").await
}

async fn queue_vm_reinstall_email(pool: &MySqlPool, instance_id: i64, meta: &Value) -> Result<()> {
    send_vm_email(pool, instance_id, meta, "vm_reinstall_completed").await
}

pub(super) async fn send_vm_email(pool: &MySqlPool, instance_id: i64, meta: &Value, template_name: &str) -> Result<()> {
    use std::collections::HashMap;
    
    info!("📧 Queueing {} email for instance {}", template_name, instance_id);
    
    // Get VM instance details
    let instance = sqlx::query("SELECT * FROM featherpanel_vm_instances WHERE id = ?")
        .bind(instance_id)
        .fetch_optional(pool)
        .await?;
    
    let instance = match instance {
        Some(i) => i,
        None => {
            warn!("⚠️ VM instance {} not found in database", instance_id);
            return Ok(());
        }
    };
    
    let user_uuid: String = instance.try_get("user_uuid")?;
    
    // Get user details
    let user = sqlx::query("SELECT * FROM featherpanel_users WHERE uuid = ?")
        .bind(&user_uuid)
        .fetch_optional(pool)
        .await?;
    
    let user = match user {
        Some(u) => u,
        None => {
            warn!("⚠️ User {} not found in database", user_uuid);
            return Ok(());
        }
    };
    
    // Get email template
    let template = sqlx::query("SELECT subject, body FROM featherpanel_mail_templates WHERE name = ? AND deleted = 'false'")
        .bind(template_name)
        .fetch_optional(pool)
        .await?;
    
    let template = match template {
        Some(t) => t,
        None => {
            warn!("⚠️ Email template '{}' not found in database", template_name);
            return Ok(());
        }
    };
    
    // Build placeholders map
    let mut placeholders: HashMap<String, String> = HashMap::new();
    
    // App config
    placeholders.insert("app_name".to_string(), get_config_value(pool, "app_name").await.unwrap_or_else(|_| "FeatherPanel".to_string()));
    placeholders.insert("app_url".to_string(), get_config_value(pool, "app_url").await.unwrap_or_else(|_| "https://featherpanel.mythical.systems".to_string()));
    placeholders.insert("support_url".to_string(), get_config_value(pool, "app_support_url").await.unwrap_or_else(|_| "https://discord.mythical.systems".to_string()));
    
    // User details
    placeholders.insert("first_name".to_string(), user.try_get("first_name").unwrap_or_else(|_| String::new()));
    placeholders.insert("last_name".to_string(), user.try_get("last_name").unwrap_or_else(|_| String::new()));
    placeholders.insert("email".to_string(), user.try_get("email").unwrap_or_else(|_| String::new()));
    placeholders.insert("username".to_string(), user.try_get("username").unwrap_or_else(|_| String::new()));
    
    // Dashboard URL
    let app_url = placeholders.get("app_url").cloned().unwrap_or_default();
    placeholders.insert("dashboard_url".to_string(), format!("{}/dashboard", app_url));
    
    // VM details
    let hostname: String = instance.try_get("hostname").unwrap_or_else(|_| format!("vm-{}", instance_id));
    let ip_address: String = instance.try_get("ip_address").unwrap_or_default();
    placeholders.insert("vm_hostname".to_string(), hostname);
    placeholders.insert("vm_ip".to_string(), ip_address);
    
    // Password (if available)
    let password = resolve_vm_access_password(pool, &instance, meta).await.unwrap_or_default();
    placeholders.insert("vm_password".to_string(), password.to_string());
    
    // Parse template
    let mut subject: String = template.try_get("subject")?;
    let mut body: String = template.try_get("body")?;
    
    for (key, value) in &placeholders {
        let placeholder = format!("{{{}}}", key);
        subject = subject.replace(&placeholder, value);
        body = body.replace(&placeholder, value);
    }
    
    let user_email: String = user.try_get("email")?;
    
    // Insert into mail queue
    let result = sqlx::query(
        "INSERT INTO featherpanel_mail_queue (user_uuid, subject, body, status, created_at, updated_at) VALUES (?, ?, ?, 'pending', NOW(), NOW())"
    )
    .bind(&user_uuid)
    .bind(&subject)
    .bind(&body)
    .execute(pool)
    .await?;
    
    let queue_id = result.last_insert_id();
    
    // Insert into mail list
    sqlx::query("INSERT INTO featherpanel_mail_list (queue_id, user_uuid, created_at, updated_at) VALUES (?, ?, NOW(), NOW())")
        .bind(queue_id)
        .bind(&user_uuid)
        .execute(pool)
        .await?;
    
    info!("✅ Queued {} email (queue_id: {}) for {}", template_name, queue_id, user_email);
    
    // Publish Redis notification to trigger mail worker
    if let Err(e) = publish_mail_notification(queue_id).await {
        warn!("⚠️ Failed to publish Redis notification for mail queue {}: {}", queue_id, e);
    }
    
    Ok(())
}

async fn get_config_value(pool: &MySqlPool, key: &str) -> Result<String> {
    let row = sqlx::query("SELECT value FROM featherpanel_settings WHERE `key` = ?")
        .bind(key)
        .fetch_optional(pool)
        .await?;
    
    match row {
        Some(r) => Ok(r.try_get("value")?),
        None => Ok(String::new()),
    }
}

async fn publish_mail_notification(queue_id: u64) -> Result<()> {
    let config = crate::config::load_config()?;
    let client = redis::Client::open(config.redis_url)?;
    let mut connection = client.get_multiplexed_async_connection().await?;
    let payload = json!({
        "queue_id": queue_id.to_string(),
        "timestamp": chrono::Utc::now().timestamp(),
    })
    .to_string();

    let _: i32 = connection
        .publish("featherpanel:mail:pending", payload)
        .await?;

    Ok(())
}

async fn resolve_vm_access_password(
    pool: &MySqlPool,
    instance: &sqlx::mysql::MySqlRow,
    meta: &Value,
) -> Result<String> {
    if let Some(password) = meta["ci_password"].as_str().filter(|value| !value.trim().is_empty()) {
        return Ok(password.to_string());
    }

    if let Ok(Some(notes)) = instance.try_get::<Option<String>, _>("notes") {
        if let Ok(parsed) = serde_json::from_str::<Value>(&notes) {
            if let Some(password) = parsed["ci_password"].as_str().filter(|value| !value.trim().is_empty()) {
                return Ok(password.to_string());
            }
        }
    }

    let vm_type: String = instance.try_get("vm_type").unwrap_or_else(|_| "qemu".to_string());
    if vm_type == "lxc" {
        let template_id: i64 = instance.try_get("template_id").unwrap_or(0);
        if template_id > 0 {
            let template = sqlx::query("SELECT lxc_root_password FROM featherpanel_vm_templates WHERE id = ?")
                .bind(template_id)
                .fetch_optional(pool)
                .await?;

            if let Some(template_row) = template {
                let password: Option<String> = template_row.try_get("lxc_root_password").ok();
                if let Some(password) = password.filter(|value| !value.trim().is_empty()) {
                    return Ok(password);
                }
            }
        }
    }

    Ok(String::new())
}
