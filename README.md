# OpenEMR Custom - Doctors Express

Custom OpenEMR fork with HL7 integration enhancements for healthcare interoperability. Built on top of the [official OpenEMR](https://github.com/openemr/openemr) codebase with custom features for HL7 message exchange with external systems via OIE (Open Integration Engine).

---

## Architecture

```
┌──────────────┐     ┌──────────────┐     ┌──────────────┐
│   OpenEMR    │────>│     OIE      │────>│   eCW / EHR  │
│  (Port 8300) │<────│ (Port 8443)  │<────│  (External)  │
└──────┬───────┘     └──────┬───────┘     └──────────────┘
       │                    │
┌──────┴───────┐     ┌──────┴───────┐
│  MariaDB     │     │  PostgreSQL  │
│  (Port 3306) │     │  (OIE DB)    │
└──────────────┘     └──────────────┘
```

### Components

| Service | Description | Port |
|---------|-------------|------|
| **OpenEMR** | Electronic Health Record system | 8300 (HTTP), 9300 (HTTPS) |
| **MariaDB** | OpenEMR database | 3306 |
| **OIE** | Open Integration Engine (Mirth Connect fork) - HL7 message router | 8443 (Web UI) |
| **PostgreSQL** | OIE database | 5432 |
| **Order Watcher** | inotify-based file watcher for HL7 order files | - |

---

## Prerequisites

- **Docker** and **Docker Compose** (v2+)
- **Git**
- **Python 3** (for mock test servers)
- ~4GB free RAM for all containers

---

## Quick Start

### 1. Clone the Repository

```bash
git clone git@github.com:Doctors-Express/openemr-custom.git
cd openemr-custom
```

### 2. Start OpenEMR (Development Mode)

```bash
cd docker/development-easy
docker compose up -d
```

This starts OpenEMR + MariaDB. Wait ~60 seconds for initial setup.

### 3. Access OpenEMR

| URL | Purpose |
|-----|---------|
| `http://localhost:8300` | OpenEMR Web UI |
| `https://localhost:9300` | OpenEMR Web UI (HTTPS) |

**Default credentials:** `admin` / `pass`

### 4. Start OIE (Integration Engine)

The OIE stack runs from a separate Docker Compose file (in the healthcare_setup directory):

```bash
cd healthcare_setup
docker compose up -d
```

| URL | Purpose |
|-----|---------|
| `https://localhost:8443` | OIE Web UI (Mirth Connect) |

**Default credentials:** `admin` / `admin`

---

## Docker Networking

OpenEMR and OIE run in **separate Docker Compose stacks**. To communicate between them:

- From OIE to OpenEMR: Use `host.docker.internal:<port>`
- From OpenEMR to OIE: Use `host.docker.internal:<port>`

Example: OpenEMR pushes HL7 messages to OIE MLLP listener at `host.docker.internal:6661`.

---

## Procedure Provider Configuration

HL7 message exchange requires configuring **Procedure Providers** in OpenEMR:

1. Go to **Procedures > Providers > Add New**
2. Configure the endpoint:

| Field | Description | Example |
|-------|-------------|---------|
| Name | Descriptive name | `OIE Lab Orders` |
| Protocol | `MLLP` or `WHTTP` | `MLLP` |
| Remote Host | `host:port` for MLLP, full URL for WHTTP | `host.docker.internal:6661` |
| Sending App | Your application ID | `OpenEMR` |
| Sending Facility | Your facility ID | `DoctorsExpress` |
| Receiving App | Target application ID | `OIE` |
| Receiving Facility | Target facility ID | `eCW` |
| DorP | Processing mode | `P` (Production) |

---

## Branch Strategy

```
main                          <- Clean OpenEMR base + setup docs
 |
 |-- feature/lab-orders-push  <- MLLP/WHTTP protocol for procedure orders
 |       PR #1 -> main
 |
 +-- feature/mdm-document-push <- Auto-push documents as MDM^T02
         PR #2 -> main (merge after PR #1)
```

| Branch | Description | Documentation |
|--------|-------------|---------------|
| `main` | Clean OpenEMR codebase + setup guide | This README |
| `feature/lab-orders-push` | MLLP and WHTTP protocol support for HL7 ORM^O01 lab orders | `LAB_ORDERS_PUSH.md` |
| `feature/mdm-document-push` | Automatic MDM^T02 document push on file upload | `MDM_DOCUMENT_PUSH.md` |

---

## OIE Channels

| Channel | Port | Protocol | Direction | Purpose |
|---------|------|----------|-----------|---------|
| CH-D Lab Orders | 6661 | MLLP | OpenEMR -> OIE -> eCW | Procedure order transmission |
| CH-E MDM Documents | 6671 | MLLP | OpenEMR -> OIE -> eCW | Document push (PDF, images) |

Channel XML files are located in `healthcare_setup/oie/channels/`.

---

## Useful Commands

```bash
# Check OpenEMR container logs
docker logs development-easy-openemr-1 -f

# Check OIE container logs
docker logs oie -f

# Check OIE channel activity
docker logs oie 2>&1 | grep "\[CH-D\]"   # Lab orders channel
docker logs oie 2>&1 | grep "\[CH-E\]"   # MDM documents channel

# Restart OpenEMR
cd docker/development-easy && docker compose restart

# Restart OIE
cd healthcare_setup && docker compose restart oie
```

---


## Branch Strategy

```
main                          <- Clean OpenEMR base + setup docs
 |
 |-- feature/lab-orders-push  <- MLLP/WHTTP protocol for procedure orders
 |       PR #1 -> main
 |
 +-- feature/mdm-document-push <- Auto-push documents as MDM^T02
         PR #2 -> main (merge after PR #1)
```

| Branch | Description | Documentation |
|--------|-------------|---------------|
| `main` | Clean OpenEMR codebase + setup guide | This README |
| `feature/lab-orders-push` | MLLP and WHTTP protocol support for HL7 ORM^O01 lab orders | `LAB_ORDERS_PUSH.md` |
| `feature/mdm-document-push` | Automatic MDM^T02 document push on file upload | `MDM_DOCUMENT_PUSH.md` |

---

## OIE Channels

| Channel | Port | Protocol | Direction | Purpose |
|---------|------|----------|-----------|---------|
| CH-D Lab Orders | 6661 | MLLP | OpenEMR -> OIE -> eCW | Procedure order transmission |
| CH-E MDM Documents | 6671 | MLLP | OpenEMR -> OIE -> eCW | Document push (PDF, images) |

Channel XML files are located in `healthcare_setup/oie/channels/`.

---

## Useful Commands
```bash

# Check OpenEMR container logs
docker logs development-easy-openemr-1 -f

# Check OIE container logs
docker logs oie -f

# Check OIE channel activity
docker logs oie 2>&1 | grep "\[CH-D\]"   # Lab orders channel
docker logs oie 2>&1 | grep "\[CH-E\]"   # MDM documents channel

# Restart OpenEMR
cd docker/development-easy && docker compose restart

```

## QUICK START 
  ```bash                                                                                                                                                                                                  
  #1. Clone the repo                                                                                                                                                                                       
  git clone git@github.com:Doctors-Express/openemr-custom.git                                                                                                                                             
  cd openemr-custom                       
                                                                                                                                                                                                          
  #2. Switch to the latest working branch                                                                                                                                                                  
  git checkout feature/mdm-document-push                                                                                                                                                                  
                                                                                                                                                                                                          
  #3. Start OpenEMR                                                                                                                                                                                      
  cd docker/development-easy
  docker compose up -d

 # 4. Wait ~60 seconds, then open:
 # - http://localhost:8300
 # - Login: admin / pass


  #To pull latest changes later:
  cd openemr-custom
  git checkout feature/mdm-document-push
  git pull origin feature/mdm-document-push

  # Restart to pick up code changes
  cd docker/development-easy
  docker compose restart
```
