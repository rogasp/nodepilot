Här är en tydlig och rimlig **v1-plan** för ett internt verktyg i **Laravel + Filament** för att hantera dina egna Linux-servrar och Docker-miljöer, med **säkerhet först** och lagom scope.

# Mål med v1

Bygga en intern kontrollpanel som kan:

* visa status för några egna Linux-servrar
* visa Docker-information
* utföra ett fåtal säkra, whitelistade actions
* logga allt som görs
* ge dig ett bra projekt för att lära dig Laravel, Filament, säkerhet och serverhantering

Det här är **inte** en “egen Portainer” och **inte** ett generellt fjärrstyrningssystem.
Det är en **säker kontrollpanel för dina vanligaste behov**.

---

# Vad v1 ska innehålla

## 1. Server inventory

Du ska kunna registrera servrar i systemet med t.ex.:

* namn
* beskrivning
* miljö: home / lab / prod / test
* IP eller hostname
* anslutningstyp
* om Docker finns
* om servern är aktiv
* senaste kontakt
* etiketter, t.ex. `mail`, `vpn`, `docker`, `db`

## 2. Read-only server status

För varje server ska du kunna se:

* online/offline
* uptime
* OS/version
* kernel
* CPU load
* RAM
* disk usage
* senaste kontakt
* eventuellt antal Docker containers

## 3. Docker overview

Om servern har Docker ska du kunna se:

* containers
* container-status
* image
* port mappings
* restart policy
* container startad/stoppad
* kort loggutdrag

## 4. Docker Compose overview

För en server eller definierade projekt:

* compose project name
* status
* vilka containers som hör till projektet
* senaste deploytid om du vill spara det
* vilken katalog/projektdefinition som används

## 5. Ett fåtal säkra actions

V1 bör bara ha några få actions, t.ex.:

* refresh status
* start container
* stop container
* restart container
* visa senaste logs
* `docker compose pull`
* `docker compose up -d`
* restart compose project

Ingen fri terminal.
Ingen möjlighet att skriva egna shell-kommandon i UI:t.

## 6. Audit log

Allt som sker ska loggas:

* vem gjorde det
* när
* mot vilken server
* vilken action
* parametrar
* resultat
* output/error i kortform

## 7. Enkel autentisering och behörighet

Även om du är ensam användare nu, bygg detta från början:

* login
* roller, minst `admin` och `viewer`
* policies i Laravel
* vissa actions bara för admin

---

# Det viktigaste teknikvalet i v1

Du har två möjliga vägar:

## Alternativ A — SSH-baserad v1

Central Laravel-app ansluter via SSH till servrarna och kör **fördefinierade kommandon**.

Detta är bäst för v1 eftersom:

* enklare att bygga
* du lär dig mycket
* du kommer snabbare till fungerande resultat
* du kan senare byta till agent-modell

## Alternativ B — Agent direkt i v1

En liten agent på varje server.

Det är bättre långsiktigt, men större jobb direkt.

### Min rekommendation

Bygg **v1 med SSH**, men designa koden så att du senare kan byta till agent.

Alltså:
Filament/UI → Action service → Connection layer → SSH executor

Inte:
Filament/UI → shell_exec direkt

---

# Rekommenderad arkitektur för v1

## Applikationsdelar

### 1. Filament adminpanel

För:

* servers
* docker hosts
* containers
* projects
* action history
* users

### 2. Domain/services-lager i Laravel

Separera logiken i tydliga services, t.ex.:

* `ServerStatusService`
* `DockerService`
* `ComposeService`
* `ServerActionService`
* `AuditLogService`
* `SshCommandRunner`

### 3. Queue jobs

Actions bör helst köras i queue om de kan ta tid.

Exempel:

* refresh server status
* fetch docker containers
* compose pull
* compose up -d

### 4. Database

Lagra:

* servrar
* projects
* senaste status
* container snapshots
* audit logs
* action results

### 5. Secrets/credentials

SSH-nycklar och ev. registry credentials måste hanteras separat och säkert.

I v1:

* helst referens till nyckel på servern där appen kör
* undvik att spara privata SSH-nycklar direkt i databasen i början

---

# Datamodell för v1

Här är en bra enkel datamodell.

## `servers`

Fält:

* id
* name
* slug
* description
* host
* port
* ssh_user
* auth_method
* ssh_key_name eller reference
* environment
* has_docker
* is_active
* last_seen_at
* last_status
* created_at
* updated_at

## `server_statuses`

Snapshot av senaste status.

* id
* server_id
* os_name
* os_version
* kernel_version
* uptime_seconds
* cpu_load_1
* cpu_load_5
* cpu_load_15
* memory_total_mb
* memory_used_mb
* disk_total_gb
* disk_used_gb
* docker_version
* docker_compose_version
* collected_at

## `docker_projects`

För kända compose-projekt.

* id
* server_id
* name
* path
* compose_file
* is_managed
* last_deployed_at
* created_at
* updated_at

## `container_snapshots`

Senaste kända containers.

* id
* server_id
* docker_project_id nullable
* container_name
* container_id
* image
* state
* status_text
* ports_json
* created_at
* updated_at
* collected_at

## `server_actions`

Logg över actions.

* id
* server_id
* user_id
* action_type
* target_type
* target_name
* parameters_json
* status
* output_text
* error_text
* started_at
* finished_at
* created_at
* updated_at

## `users`

Vanlig Laravel user.

Lägg ev. till:

* role

---

# Filament-sidor i v1

## 1. Dashboard

Visar t.ex.:

* antal servrar
* online/offline
* antal Docker-servrar
* containers running/stopped
* senaste actions
* senaste fel

## 2. Servers

Tabell med:

* namn
* host
* miljö
* status
* Docker ja/nej
* senaste kontakt
* actions: view, refresh

## 3. Server detail

En serverdetaljsida med sektioner:

* generell info
* systemstatus
* Docker-status
* Compose projects
* senaste actions
* senaste fel/loggar

## 4. Docker projects

Visa compose-projekt per server.

## 5. Containers

Lista över containers, filtrerat per server/projekt.

## 6. Action history

Audit log / körhistorik.

## 7. Users

Enkel användarhantering.

---

# Funktioner du bör bygga först

Bygg inte allt samtidigt. Kör i denna ordning.

## Fas 1 — Grund

* Laravel-app
* Filament installerat
* login
* users
* servers CRUD
* roller/policies
* audit log-tabell

## Fas 2 — SSH-anslutning

* testa SSH mot en server
* bygg `SshCommandRunner`
* kör ett säkert testkommando, t.ex. `uptime`
* bygg robust felhantering

## Fas 3 — Read-only status

* hämta:

  * `uptime`
  * `hostnamectl`
  * `free -m`
  * `df -h`
  * `cat /etc/os-release`
* spara status i `server_statuses`
* visa i Filament

## Fas 4 — Docker read-only

* `docker ps`
* `docker images` vid behov senare
* `docker compose ls`
* spara snapshots
* visa i Filament

## Fas 5 — Första actions

* restart container
* stop/start container
* hämta logs
* refresh status manuellt

## Fas 6 — Compose actions

* `docker compose pull`
* `docker compose up -d`
* restart compose project

---

# Säkerhetsregler för v1

Detta är den viktigaste delen.

## 1. Ingen fri kommandoruta

Användaren ska aldrig skriva shell-kommandon i UI:t.

Istället:

* action = `restart_container`
* parameter = container name

Backend mappar detta till ett säkert kommando.

## 2. Whitelistade actions

Skapa en fast lista med tillåtna actions.

Exempel:

* `server.refresh_status`
* `docker.container.start`
* `docker.container.stop`
* `docker.container.restart`
* `docker.container.logs`
* `docker.compose.pull`
* `docker.compose.up`
* `docker.compose.restart`

## 3. Strikt validering

Tillåt bara parametrar som matchar det du redan känner till.

Exempel:

* container måste finnas i senaste snapshot
* compose project måste finnas registrerat i databasen

## 4. Begränsad SSH-användare

Skapa helst en särskild användare på servrarna, inte root.

Om sudo behövs:

* ge bara exakt de kommandon som behövs
* helst NOPASSWD bara för en mycket smal whitelist

## 5. Ingen lagring av lösenord

Använd SSH-nycklar, inte lösenord.

## 6. Logga allt

All action execution ska loggas.

## 7. Bekräftelse på känsliga actions

Exempel:

* restart compose
* stop container
* ev. reboot senare

## 8. Rate limit eller action lock

Undvik att samma action kan spammas.

---

# Exempel på whitelistad kommandostrategi

I backend definierar du själv vilka kommandon som finns.

Exempelidé:

* `getSystemStatus()`
* `listDockerContainers()`
* `restartContainer($name)`
* `getContainerLogs($name, $tail = 100)`
* `composePull($projectPath)`
* `composeUp($projectPath)`

Och varje sådan metod bygger ett säkert kommando internt.

Inte att UI skickar in `"docker restart mycontainer"`.

---

# Vad som inte ska vara med i v1

För att hålla projektet säkert och rimligt:

* ingen web terminal
* ingen SSH-konsol i browsern
* ingen filuppladdning till server
* ingen editor för compose-filer
* ingen root access via UI
* ingen generell command runner
* ingen auto-discovery av okända servrar
* inget publikt multi-tenant-stöd
* inget eget registry-management med push/build i v1

---

# Hur Docker Registry passar i v1

Mitt råd: håll detta minimalt eller vänta till v1.5.

Om du ändå vill ha med något:

## Minimal registry-del

* lagra registry endpoints
* lagra repo-namn
* visa vilken image/tag som körs på servern
* jämför mot “önskad tag” manuellt

Men bygg inte full registry manager i v1.
Fokusera först på servrar + Docker + Compose.

---

# Rekommenderad teknisk stack

För ditt projekt tycker jag detta är lagom:

* **Laravel**
* **Filament**
* **PostgreSQL**
* **Redis** för queue/cache senare
* **Laravel Queue**
* **SSH via PHP-bibliotek**, t.ex. phpseclib
* **Spatie activity log** kan vara värd att titta på, eller egen auditlogg
* **Filament Shield** eller vanliga policies för roller/behörighet

---

# Rekommenderad projektstruktur

Ungefär så här:

* `app/Domain/Servers/`
* `app/Domain/Docker/`
* `app/Domain/Actions/`
* `app/Infrastructure/Ssh/`
* `app/Filament/Resources/`
* `app/Jobs/`
* `app/Policies/`

Det viktiga är att hålla Filament-resources tunna.
Lägg logiken i services, inte i panelklasserna.

---

# Konkreta v1-user stories

## US1 — Register server

As an admin, I want to register a Linux server so that I can manage it from the panel.

## US2 — View server status

As an admin, I want to see the current status of a server so that I can quickly understand if it is healthy.

## US3 — View Docker containers

As an admin, I want to see containers on a server so that I can understand what is running.

## US4 — Restart container

As an admin, I want to restart a known container so that I can recover a failing service safely.

## US5 — View action history

As an admin, I want to see what actions were executed so that I have traceability and control.

---

# Förslag på leveransplan

## Etapp 1

**Foundation**

* nytt Laravel-projekt
* PostgreSQL
* Filament
* auth
* users/roles
* servers table + CRUD

## Etapp 2

**Secure SSH layer**

* SSH connection test
* central config
* nyckelhantering
* `SshCommandRunner`
* första read-only command

## Etapp 3

**Status**

* collect server status
* store snapshot
* dashboard widgets
* status page

## Etapp 4

**Docker visibility**

* list containers
* list projects
* logs view
* snapshots

## Etapp 5

**Controlled actions**

* start/stop/restart
* compose pull/up
* confirmations
* audit logs

## Etapp 6

**Hardening**

* stricter policies
* better logging
* queue jobs
* retry/error handling
* SSH hardening review

---

# Min rekommendation om första praktiska steget

Börja inte med Docker-actions direkt.

Börja med detta:

1. Skapa projektet i Laravel + Filament
2. Bygg `servers` CRUD
3. Få en server att svara via SSH
4. Hämta `uptime`, `free -m`, `df -h`
5. Visa resultat i Filament

När det fungerar har du redan:

* riktig nytta
* första tekniska kärnan
* bra grund att bygga vidare på

---

# Min slutliga rekommendation för v1-scope

**V1 ska vara:**

En intern, säker kontrollpanel för ett fåtal egna Linux-servrar, med:

* server inventory
* read-only status
* Docker overview
* Compose overview
* några få whitelistade actions
* full audit log

Inte mer än så.

Det räcker långt, blir användbart snabbt och håller projektet under kontroll.

Jag kan också ta nästa steg och skriva en **konkret backlog för v1 i rätt ordning**, till exempel 10–15 issues med titel, beskrivning och rekommenderad implementation.
