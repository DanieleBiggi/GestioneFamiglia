"""HTTP integration tests against a disposable application and MySQL 5.6."""
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime, timedelta
from zoneinfo import ZoneInfo
from hashlib import sha256
from http.client import HTTPConnection
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import json
import os
from pathlib import Path
import re
import socket
import ssl
import subprocess
import threading
import time
from urllib.error import HTTPError
from urllib.parse import urlencode
from urllib.request import ProxyHandler, HTTPSHandler, Request, build_opener

app = Path(os.environ["GF_MENU_TEST_APP"])
temp = Path(os.environ["GF_MENU_TEST_DIR"])
base = "https://127.0.0.1:38082/Gestionale25/"
token = "menu_ci_token_local_only_0123456789"
api_headers = {"X-GF-Api-Key": token}
oauth_token = "menu_ci_oauth_token_local_only_012345"
oauth_headers = {"Authorization": f"Bearer {oauth_token}"}
opener = build_opener(ProxyHandler({}), HTTPSHandler(context=ssl.create_default_context(cafile=temp / "tls.crt")))


class TestProxy(BaseHTTPRequestHandler):
    def forward(self):
        # TLS terminates here, like a front-end proxy. The PHP router is test-only.
        size = int(self.headers.get("Content-Length", 0))
        conn = HTTPConnection("127.0.0.1", 38081, timeout=15)
        try:
            conn.request(self.command, self.path, self.rfile.read(size), dict(self.headers))
            response = conn.getresponse()
            body = response.read()
            self.send_response(response.status)
            self.send_header("Content-Type", response.getheader("Content-Type", "text/plain"))
            self.send_header("Content-Length", str(len(body)))
            self.end_headers()
            self.wfile.write(body)
        finally:
            conn.close()

    do_GET = forward
    do_POST = forward

    def log_message(self, *_):
        pass


def request(path, *, family=None, form=None, payload=None, headers=None, status=200, raw=False):
    headers = dict(headers or {})
    if family:
        headers["Cookie"] = f"PHPSESSID={family}"
    body = None
    if form is not None:
        headers["Content-Type"] = "application/x-www-form-urlencoded"
        body = urlencode(form).encode()
    if payload is not None:
        headers["Content-Type"] = "application/json"
        body = json.dumps(payload).encode()
    try:
        response = opener.open(Request(base + path, data=body, headers=headers), timeout=20)
    except HTTPError as error:
        response = error
    with response:
        result = response.read().decode()
        allowed = status if isinstance(status, tuple) else (status,)
        assert response.status in allowed, (path, response.status, result[:500])
    return result if raw else json.loads(result)


def sql(command):
    return subprocess.check_output([
        "docker", "exec", "-e", f"MYSQL_PWD={os.environ['DB_PASS']}", os.environ["GF_MENU_TEST_CONTAINER"],
        "mysql", "-h127.0.0.1", "-uroot", "-N", "--default-character-set=utf8mb4",
        os.environ["DB_NAME"], "-e", command,
    ], text=True).strip()


def editor(family="family-a", kind="master"):
    return request(f"ajax/menu_cene_config.php?kind={kind}", family=family)


def save(config, revision, family="family-a", kind="master", status=200, csrf="test-csrf"):
    return request("ajax/menu_cene_config.php", family=family, status=status, form={
        "kind": kind, "json": json.dumps(config), "revision": revision, "csrf_token": csrf,
    })


def migration(family, family_id, operation=None, preview=None, status=200):
    path = "menu_cene_migrazione.php"
    if operation is None:
        return request(path, family=family, raw=True, status=status)
    fields = dict(re.findall(r'name="(csrf_token|expected_hash)" value="([^"]+)"', preview))
    assert set(fields) == {"csrf_token", "expected_hash"}, preview[:400]
    return request(path, family=family, raw=True, status=status, form={
        **fields, "operation": operation, "confirm": "1", "family_id": family_id,
    })


def api(path, payload=None, request_id=None, status=200):
    headers = dict(api_headers)
    if request_id:
        headers["X-GF-Request-Id"] = request_id
    return request("api/v1/" + path, headers=headers, payload=payload, status=status)


def mcp(name, arguments=None, headers=api_headers):
    reply = request("api/mcp.php", headers=headers, payload={
        "jsonrpc": "2.0", "id": 1, "method": "tools/call",
        "params": {"name": name, "arguments": arguments or {}},
    })
    assert "result" in reply, reply
    result = reply["result"]
    assert not result["isError"], result
    return json.loads(result["content"][0]["text"])


def monday(master):
    return master["stagioni"]["Estivo"]["2"]["Lunedì"]


def configure_api(family):
    (temp / "api-family").write_text(str(family))
    config = app / "includes/api_v1_config.php"
    if not config.exists():
        config.write_text(
            "<?php return ['enabled'=>true,'family_id'=>(int)file_get_contents(getenv('GF_MENU_TEST_DIR').'/api-family')"
            + ",'token_sha256'=>'" + sha256(token.encode()).hexdigest()
            + "','mcp_rest_base_url'=>'" + base + "api/v1/'"
            + ",'mcp_oauth_enabled'=>true,'mcp_internal_key'=>'" + "f" * 64 + "'];\n"
        )


def run():
    configure_api(101)
    for _ in range(80):
        try:
            with socket.create_connection(("127.0.0.1", 38081), timeout=.25):
                break
        except OSError:
            time.sleep(.25)
    else:
        raise RuntimeError("PHP server did not start")
    original = editor()["data"]

    files = {p: p.read_bytes() for p in (app / "config/menu_cene").rglob("*.json")}
    history = sql("SELECT id_famiglia,HEX(piatto) FROM menu_cene_settimanale ORDER BY id")
    groceries = sql("SELECT * FROM lista_spesa")
    assert monday(original)["cena"] == "Pasta; INSALATA + tè 🍋"
    assert editor()["revision"] is None
    assert not save(original, "", status=409)["success"]
    assert "cfgImport" not in request("menu_cene_config.php?section=ricette", family="family-a", raw=True)

    preview = migration("family-a", 101)
    assert "Anteprima in sola lettura" in preview
    assert sql("SELECT COUNT(*) FROM menu_cene_master") == "0"
    migration("family-a", 202, "migrate", preview, status=403)
    source = app / "config/menu_cene/101/master.json"
    modified = json.loads(files[source])
    modified["anno_scolastico"] = "2027-2028"
    source.write_text(json.dumps(modified))
    assert "Migrazione non eseguita" in migration("family-a", 101, "migrate", preview)
    assert sql("SELECT COUNT(*) FROM menu_cene_master") == "0"
    source.write_bytes(files[source])

    error_preview = migration("family-error", 303)
    sql("CREATE TRIGGER fail_menu_slot BEFORE INSERT ON menu_cene_master_piatti FOR EACH ROW "
        "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='forced rollback'")
    assert "Migrazione non eseguita" in migration("family-error", 303, "migrate", error_preview)
    for table in ("menu_cene_master", "piatti", "ricette"):
        assert sql(f"SELECT COUNT(*) FROM {table}") == "0"
    sql("DROP TRIGGER fail_menu_slot")

    preview2 = migration("family-a2", 101)
    with ThreadPoolExecutor(max_workers=2) as pool:
        results = list(pool.map(lambda args: migration(*args),
                                [("family-a", 101, "migrate", preview), ("family-a2", 101, "migrate", preview2)]))
    assert sum("Migrazione completata" in result for result in results) == 1
    assert sql("SELECT COUNT(*) FROM menu_cene_master WHERE id_famiglia=101 AND attivo=0") == "1"
    assert api("menu_cene_master.php")["master"] == original

    activation = migration("family-a", 101)
    sql("UPDATE ricette SET istruzioni='alterata' WHERE id_famiglia=101")
    assert "Migrazione non eseguita" in migration("family-a", 101, "activate", activation)
    assert sql("SELECT SUM(attivo) FROM menu_cene_master") == "0"
    sql("UPDATE ricette SET istruzioni='Ricetta 101' WHERE id_famiglia=101")
    assert "Master attivato" in migration("family-a", 101, "activate", activation)
    assert editor()["data"] == original
    assert api("menu_cene_master.php")["master"] == original
    assert editor("family-b")["revision"] is None
    assert editor("family-b", "ricette")["data"]["ricette"][0]["istruzioni"] == "Ricetta 202"

    if os.environ.get("GF_MENU_BROWSER"):
        subprocess.run(["node", str(Path(__file__).with_name("editor_browser.cjs"))], check=True)
        assert monday(editor()["data"])["cena"] == "Modifica libera dal browser"
        assert editor()["data"]["stagioni"]["Estivo"]["2"]["Mercoledì"]["cena"] == "Prima riga\nSeconda riga"

    current = editor()
    monday(current["data"])["cena"] = "Libero;  tè + MELA"
    assert not save(current["data"], current["revision"], csrf="", status=403)["success"]
    assert save(current["data"], current["revision"])["success"]
    assert not save(original, current["revision"], "family-a2", status=409)["success"]
    assert not save(original, editor()["revision"], "family-b", status=409)["success"]
    b_preview = migration("family-b", 202)
    assert "Migrazione completata" in migration("family-b", 202, "migrate", b_preview)
    b_activation = migration("family-b", 202)
    assert "Master attivato" in migration("family-b", 202, "activate", b_activation)
    assert not save(original, editor()["revision"], "family-b", status=409)["success"]
    assert editor("family-b", "ricette")["data"]["ricette"][0]["istruzioni"] == "Ricetta 202"
    assert monday(api("menu_cene_master.php")["master"])["cena"] == "Libero;  tè + MELA"
    assert monday(mcp("leggi_menu_master_cene")["master"])["cena"] == "Libero;  tè + MELA"

    # Two simultaneous web requests must materialize only one set of five rows.
    week_path = "ajax/get_menu_cene.php?week_start=2026-09-14"
    with ThreadPoolExecutor(max_workers=2) as pool:
        weeks = list(pool.map(lambda family: request(week_path, family=family), ("family-a", "family-a2")))
    assert sum(week["generated"] for week in weeks) == 1
    assert weeks[0]["items"] == weeks[1]["items"]
    assert weeks[0]["items"][0]["piatto"] == "Libero;  tè + MELA\nZucchine"
    assert len(weeks[0]["items"][1]["piatto"].splitlines()[0]) == 500
    assert sql("SELECT COUNT(*) FROM menu_cene_settimanale WHERE id_famiglia=101 AND week_start='2026-09-14'") == "5"
    b_week = request(week_path, family="family-b")
    assert b_week["items"][0]["piatto"].startswith("Pasta; INSALATA")
    assert "Libero" in json.dumps(api("menu_cene.php?week_start=2026-09-14"))
    assert "Libero" in json.dumps(mcp("leggi_menu_settimanale", {"week_start": "2026-09-14"}))

    payload = {"ambito": "master", "stagione": "Estivo", "settimana_ciclo": 2, "operazioni": [
        {"azione": "sostituisci", "giorno": "Lunedì", "piatto": "Pasta"},
    ]}
    preview = api("menu_cene_modifica.php", dict(payload, dry_run=True))["anteprima"]
    assert monday(api("menu_cene_master.php")["master"])["cena"].startswith("Libero")
    stale = dict(payload, expected_hash="a" * 64)
    assert not api("menu_cene_modifica.php", stale, "stale-request-01", status=409)["success"]
    valid = dict(payload, expected_hash=preview["expected_hash"])
    assert api("menu_cene_modifica.php", valid, "valid-request-01")["aggiornato"]
    assert not api("menu_cene_modifica.php", valid, "valid-request-01", status=409)["success"]

    payload["operazioni"][0]["piatto"] = "MCP libero 🍋"
    preview = mcp("anteprima_modifica_menu_cene", {"payload": payload})["anteprima"]
    result = mcp("modifica_menu_cene", {"payload": dict(payload, expected_hash=preview["expected_hash"]),
                                     "confirm": True, "request_id": "mcp-save-request-001"})
    assert result["aggiornato"]
    assert monday(editor()["data"])["cena"] == "MCP libero 🍋"
    assert request(week_path, family="family-a")["items"] == weeks[0]["items"]

    weekly_payload = {"ambito": "settimana", "week_start": "2020-01-06", "operazioni": [
        {"azione": "sostituisci", "giorno": "Martedì", "piatto": "Modifica settimanale"},
    ]}
    weekly_preview = api("menu_cene_modifica.php", dict(weekly_payload, dry_run=True))["anteprima"]
    assert api("menu_cene_modifica.php", dict(weekly_payload, expected_hash=weekly_preview["expected_hash"]),
               "weekly-request-01")["aggiornato"]
    assert sql("SELECT COUNT(*) FROM menu_cene_settimanale WHERE id_famiglia=101 AND week_start='2020-01-06'") == "5"

    recipe = editor(kind="ricette")
    recipe["data"]["ricette"][0]["istruzioni"] = "Istruzioni aggiornate"
    assert save(recipe["data"], recipe["revision"], kind="ricette")["success"]
    assert editor(kind="ricette")["data"] == recipe["data"]
    assert editor("family-b", "ricette")["data"]["ricette"][0]["istruzioni"] == "Ricetta 202"

    # A failed version write must retain both the active version and version count.
    current = editor()
    count = sql("SELECT COUNT(*) FROM menu_cene_master WHERE id_famiglia=101")
    sql("CREATE TRIGGER fail_edit_slot BEFORE INSERT ON menu_cene_master_piatti FOR EACH ROW "
        "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='forced rollback'")
    monday(current["data"])["cena"] = "Scrittura fallita"
    assert not save(current["data"], current["revision"], status=500)["success"]
    sql("DROP TRIGGER fail_edit_slot")
    assert sql("SELECT COUNT(*) FROM menu_cene_master WHERE id_famiglia=101") == count
    assert sql("SELECT COUNT(*) FROM menu_cene_master WHERE id_famiglia=101 AND attivo=1") == "1"
    assert monday(editor()["data"])["cena"] == "MCP libero 🍋"

    sql("INSERT INTO temi (id,nome,background_color,text_color,primary_color,secondary_color) "
        "VALUES (1,'Test','#000000','#FFFFFF','#111111','#222222');"
        "INSERT INTO utenti (id,username,password,nome,cognome,email,id_famiglia_attuale,"
        "id_famiglia_gestione,admin,bilancio_voluto_fine_anno,userlevelid,profile) "
        "VALUES (1,'test','disabled','Test','Menu','test@example.invalid',101,101,0,0,0,'');"
        "INSERT INTO utenti2famiglie (id_utente,id_famiglia) VALUES (1,101);"
        "INSERT INTO gf_oauth_access_tokens (token_hash,id_utente,id_famiglia,client_id,resource,scope,expires_at) "
        f"VALUES ('{sha256(oauth_token.encode()).hexdigest()}',1,101,'test',"
        "'https://www.gestionefamiglia.it/Gestionale25/api/mcp.php','family:read',"
        "DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR));")
    assert monday(mcp("leggi_menu_master_cene", headers=oauth_headers)["master"])["cena"] == "MCP libero 🍋"

    configure_api(202)
    assert monday(api("menu_cene_master.php")["master"])["cena"] == monday(original)["cena"]
    request("api/mcp.php", headers=oauth_headers, status=401, payload={
        "jsonrpc": "2.0", "id": 2, "method": "tools/list",
    })
    configure_api(101)
    assert sql("SELECT id_famiglia,HEX(piatto) FROM menu_cene_settimanale WHERE week_start='2020-01-06' AND giorno='Lunedi' ORDER BY id") == history
    assert sql("SELECT * FROM lista_spesa") == groceries
    assert all(path.read_bytes() == data for path, data in files.items())

    # Operational rollback switches the source and preserves the relational version.
    active_id = sql("SELECT id_master FROM menu_cene_master WHERE id_famiglia=101 AND attivo=1")
    sql(f"UPDATE menu_cene_master SET attivo=0 WHERE id_famiglia=101 AND id_master={int(active_id)}")
    assert api("menu_cene_master.php")["master"] == original
    assert editor()["revision"] is None
    assert request(week_path, family="family-a")["items"] == weeks[0]["items"]
    sql(f"UPDATE menu_cene_master SET attivo=1 WHERE id_famiglia=101 AND id_master={int(active_id)}")
    assert monday(api("menu_cene_master.php")["master"])["cena"] == "MCP libero 🍋"
    # PR 2: exact master occurrences, length limit, family isolation.
    first = weeks[0]["items"][0]
    assert [(r["nome"],r["tipo"]) for r in first["collegamenti"]] == [
        ("Libero","principale"),("tè","principale"),("MELA","principale"),("Zucchine","contorno")]
    assert len(weeks[0]["items"][1]["collegamenti"][0]["nome"]) == 500
    assert [r["tipo"] for r in weeks[0]["items"][2]["collegamenti"]][:2] == ["principale","principale"]
    assert {r["id_piatto"] for r in weeks[0]["catalogo"]}.isdisjoint(
        {r["id_piatto"] for r in b_week["catalogo"]})
    foreign = b_week["catalogo"][0]["id_piatto"]
    dish_id = first["collegamenti"][0]["id_piatto"]
    row_id = first["id"]
    def edit(row, text, selection=None, status=200, family="family-a", note=None):
        form={"id":row["id"], "piatto":text, "revision":row["revision"],
              "catalogo":json.dumps(selection or [])}
        if note is not None: form["note"]=note
        return request("ajax/update_menu_cena.php", family=family, status=status, form=form)
    assert not edit(first,"Libero",[{"id_piatto":foreign,"tipo":"principale"}],422)["success"]
    assert not edit(first,"Libero",status=404,family="family-b")["success"]
    assert request(week_path,family="family-a")["items"][0]==first

    # A note belongs to a day, never to a dish or another family.
    assert weeks[0]["note_configurabili"] is True
    assert not edit(first,first["piatto"],status=422,note="x"*1001)["success"]
    assert not edit(first,first["piatto"],status=404,family="family-b",note="riservata")["success"]
    assert edit(first,first["piatto"],note="Ospiti & preparazione")["success"]
    noted=request(week_path,family="family-a")["items"][0]
    assert noted["note"]=="Ospiti & preparazione" and noted["collegamenti"]==first["collegamenti"]
    assert not edit(first,first["piatto"],status=409,note="stale")["success"]
    assert edit(noted,noted["piatto"])["success"]
    assert request(week_path,family="family-a")["items"][0]["note"]=="Ospiti & preparazione"
    assert edit(noted,noted["piatto"],note="")["success"]
    assert request(week_path,family="family-a")["items"][0]==first

    # Recipe association is deliberately different from the displayed name.
    sql(f"UPDATE piatti SET id_ricetta=(SELECT id_ricetta FROM ricette WHERE id_famiglia=101 AND codice='pasta') WHERE id_piatto={dish_id}")
    for result in (api("menu_cene.php?week_start=2026-09-14"),
                   mcp("leggi_menu_settimanale",{"week_start":"2026-09-14"}),
                   request("ajax/export_menu_spesa.php?week_start=2026-09-14",family="family-a")):
        assert any(r["id"]=="pasta" and r["istruzioni"]=="Istruzioni aggiornate" for r in result["ricette"]),result
        assert not any(r["piatto"]=="Libero" for r in result["non_associati"])
    sql(f"UPDATE piatti SET id_ricetta=NULL WHERE id_piatto={dish_id}")
    sql("CREATE TRIGGER fail_generation BEFORE INSERT ON menu_cene_piatti FOR EACH ROW "
        "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='forced generation rollback'")
    assert not request("ajax/get_menu_cene.php?week_start=2026-10-12",family="family-a",status=500)["success"]
    sql("DROP TRIGGER fail_generation")
    assert sql("SELECT COUNT(*) FROM menu_cene_settimanale WHERE id_famiglia=101 AND week_start='2026-10-12'")=="0"
    # Missing days re-generated with current master IDs; existing ones untouched.
    missing_id=weeks[0]["items"][4]["id"]
    sql(f"DELETE FROM menu_cene_settimanale WHERE id={missing_id}")
    partial=request(week_path,family="family-a")
    assert not partial["generated"] and partial["items"][4]["collegamenti"]
    assert partial["items"][0]==first
    # Explicit selection, stale revision, free text, failure rollback.
    pasta_id=next(r["id_piatto"] for r in partial["catalogo"] if r["nome"]=="Pasta")
    selection=[{"id_piatto":pasta_id,"tipo":"principale"}]
    assert edit(first,"Pasta",selection)["success"]
    chosen=request(week_path,family="family-a")["items"][0]
    assert chosen["piatto"]=="Pasta" and chosen["collegamenti"]==[
        {"id_piatto":pasta_id,"nome":"Pasta","tipo":"principale","ordine":0}]
    assert not edit(first,"Sovrascrittura",status=409)["success"]
    sql("CREATE TRIGGER fail_week_link BEFORE INSERT ON menu_cene_piatti FOR EACH ROW "
        "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='forced weekly rollback'")
    assert not edit(chosen,"Libero",[{"id_piatto":dish_id,"tipo":"principale"}],500)["success"]
    sql("DROP TRIGGER fail_week_link")
    assert request(week_path,family="family-a")["items"][0]==chosen
    assert edit(chosen,"Testo libero")["success"]
    free=request(week_path,family="family-a")["items"][0]
    assert free["piatto"]=="Testo libero" and free["collegamenti"]==[]
    assert edit(free,"Pasta")["success"]
    # Typed names still use fallback and do not silently acquire a link.
    assert request(week_path,family="family-a")["items"][0]["collegamenti"]==[]
    assert any(r["id"]=="pasta" for r in api("menu_cene.php?week_start=2026-09-14")["ricette"])
    # REST/MCP materialization and swap maintain master links and clear edited text.
    monday_fresh="2026-09-28"
    assert sql(f"SELECT COUNT(*) FROM menu_cene_settimanale WHERE week_start='{monday_fresh}'")=="0"
    assert all(r["origine"]=="previsto_master" for r in api(f"menu_cene.php?week_start={monday_fresh}")["items"])
    assert sql(f"SELECT COUNT(*) FROM menu_cene_settimanale WHERE week_start='{monday_fresh}'")=="0"
    payload={"ambito":"settimana","week_start":monday_fresh,"operazioni":[
        {"azione":"sostituisci","giorno":"Lunedì","piatto":"Piatto nuovo via MCP"}]}
    preview=mcp("anteprima_modifica_menu_cene",{"payload":payload})["anteprima"]
    assert mcp("modifica_menu_cene",{"payload":dict(payload,expected_hash=preview["expected_hash"]),
        "confirm":True,"request_id":"pr2-week-mcp-0001"})["aggiornato"]
    fresh_path=f"ajax/get_menu_cene.php?week_start={monday_fresh}"
    fresh=request(fresh_path,family="family-a")["items"]
    assert fresh[0]["piatto"].startswith("Piatto nuovo via MCP")
    assert all(r["tipo"]=="contorno" for r in fresh[0]["collegamenti"])
    assert fresh[1]["collegamenti"]
    payload["operazioni"]=[{"azione":"scambia","giorno":"Martedì","altro_giorno":"Venerdì"}]
    preview=api("menu_cene_modifica.php",dict(payload,dry_run=True))["anteprima"]
    assert api("menu_cene_modifica.php",dict(payload,expected_hash=preview["expected_hash"]),"pr2-week-swap-0001")["aggiornato"]
    swapped=request(fresh_path,family="family-a")["items"]
    assert swapped[1]["collegamenti"]==fresh[4]["collegamenti"]
    assert swapped[4]["collegamenti"]==fresh[1]["collegamenti"]
    # Import remains text-only, clearing old references, without altering groceries.
    assert request("ajax/import_menu_cene.php",family="family-a",form={
        "week_start":monday_fresh,"items":"Pasta\nA\nB\nC\nD"})["success"]
    assert all(not r["collegamenti"] for r in request(fresh_path,family="family-a")["items"])
    # Use administrator test permissions for the browser fixture after OAuth setup.
    sql("UPDATE utenti2famiglie SET userlevelid=-1 WHERE id_utente=1 AND id_famiglia=101")
    assert sql("SELECT * FROM lista_spesa")==groceries
    # PR3: catalog CRUD, previews bound to changes, recipe assignment, shopping edit/delete.
    cat=mcp("leggi_catalogo_piatti")
    assert request("ajax/menu_catalogo.php",family="family-a")["success"]
    assert cat["piatti"] and cat["ricette"]
    payload={"risorsa":"ricetta","azione":"crea","campi":{"nome":"Ricetta PR3","istruzioni":"Preparazione PR3"}}
    p=mcp("anteprima_catalogo_menu",{"payload":payload})
    assert not any(r["nome"]=="Ricetta PR3" for r in api("menu_catalogo.php")["ricette"])
    rid=mcp("modifica_catalogo_menu",{"payload":dict(payload,expected_hash=p["expected_hash"]),"confirm":True,"request_id":"pr3-recipe-create-01"})["id"]
    payload={"risorsa":"piatto","azione":"crea","campi":{"nome":"Piatto PR3","id_ricetta":rid}}
    p=api("menu_catalogo.php",dict(payload,dry_run=True))
    assert not api("menu_catalogo.php",dict(payload,campi={"nome":"Piatto diverso"},expected_hash=p["expected_hash"]),"pr3-dish-conflict-01",409)["success"]
    did=api("menu_catalogo.php",dict(payload,expected_hash=p["expected_hash"]),"pr3-dish-create-01")["id"]
    assert any(int(r["id_piatto"])==did and int(r["id_ricetta"])==rid for r in api("menu_catalogo.php")["piatti"])
    foreign=int(sql("SELECT id_piatto FROM piatti WHERE id_famiglia=202 LIMIT 1"))
    assert not api("menu_catalogo.php",{"risorsa":"piatto","azione":"archivia","id":foreign,"dry_run":True},status=422)["success"]
    payload={"ambito":"settimana","week_start":"2026-09-28","operazioni":[{"azione":"aggiungi","giorno":"Lunedì","id_piatto":did}]}
    p=mcp("anteprima_modifica_menu_cene",{"payload":payload})["anteprima"]
    assert mcp("modifica_menu_cene",{"payload":dict(payload,expected_hash=p["expected_hash"]),"confirm":True,"request_id":"pr3-menu-id-0001"})["aggiornato"]
    assert any(r["id_piatto"]==did for r in request(fresh_path,family="family-a")["items"][0]["collegamenti"])
    result=api("menu_cene.php?week_start=2026-09-28")
    assert any(r["nome"]=="Ricetta PR3" for r in result["ricette"])
    assert any(r["id_piatto"]==did for r in result["collegamenti"]["Lunedì"])
    payload={"risorsa":"piatto","azione":"archivia","id":did}
    p=api("menu_catalogo.php",dict(payload,dry_run=True))
    assert api("menu_catalogo.php",dict(payload,expected_hash=p["expected_hash"]),"pr3-dish-archive-01")["success"]
    assert any(r["id_piatto"]==did for r in request(fresh_path,family="family-a")["items"][0]["collegamenti"])
    item=api("spesa.php",{"items":[{"nome":"Test PR3","quantita":"1","note":"Pasta, Lunedì"}]},"pr3-spesa-add-0001",201)["ids"][0]
    payload={"azione":"modifica","id":item,"campi":{"quantita":"2","checked":True}}
    p=mcp("anteprima_modifica_spesa",{"payload":payload})
    assert mcp("modifica_prodotto_spesa",{"payload":dict(payload,expected_hash=p["expected_hash"]),"confirm":True,"request_id":"pr3-spesa-edit-0001"})["success"]
    row=next(r for r in api("spesa.php")["items"] if int(r["id"])==item)
    assert row["quantita"]=="2" and row["note"]=="Pasta, Lunedì" and int(row["checked"])==1
    payload={"azione":"elimina","id":item}
    p=api("spesa_modifica.php",dict(payload,dry_run=True))
    assert api("spesa_modifica.php",dict(payload,expected_hash=p["expected_hash"]),"pr3-spesa-delete-01")["success"]
    assert sql("SELECT * FROM lista_spesa")==groceries
    print("OK: catalogo, ricettario, modifica per ID e lista spesa REST/MCP")
    if os.environ.get("GF_MENU_BROWSER"):
        subprocess.run(["node", str(Path(__file__).with_name("weekly_browser.cjs"))], check=True)
    assert sql("SELECT * FROM lista_spesa")==groceries
    # PR4: read-only forecasts, explicit shared associations, legacy fallback, swap,
    # removal preserves stale snapshots, reassignment, rollback, family isolation.
    verify="spesa_verifica.php?week_start=2026-09-28"
    view=mcp("leggi_verifica_spesa",{"week_start":"2026-09-28"})
    linked=next(t for t in view["targets"] if t["id_piatto_snapshot"]==did)
    free=next(t for t in view["targets"] if t["giorno"]=="Mercoledì" and t["tipo"]=="principale")
    assert linked["id_menu_piatto"] and free["id_menu_piatto"] is None
    payload={"week_start":"2026-09-28","operazioni":[{"azione":"crea","campi":{"nome":"Condiviso PR4","quantita":"1 kg","note":"Conservare al fresco"},"target_keys":[linked["key"],free["key"]]}]}
    p=mcp("anteprima_spesa_relazionale",{"payload":payload})
    assert not any(i["nome"]=="Condiviso PR4" for i in api("spesa.php")["items"])
    invalid=dict(payload,operazioni=[dict(payload["operazioni"][0],target_keys=["a"*64])])
    assert not api("spesa_verifica.php",dict(invalid,dry_run=True),status=422)["success"]
    item=mcp("modifica_spesa_relazionale",{"payload":dict(payload,expected_hash=p["expected_hash"]),"confirm":True,"request_id":"pr4-spesa-create-01"})["ids"][0]
    assert not api("spesa_verifica.php",dict(payload,expected_hash=p["expected_hash"]),"pr4-spesa-stale-001",409)["success"]
    view=api(verify)
    assert all(any(i["id"]==item for i in t["items"]) for t in view["targets"] if t["key"] in [linked["key"],free["key"]])
    row=next(i for i in view["items"] if i["id"]==item)
    assert row["note"]=="Conservare al fresco" and len(row["associazioni"])==2
    assert not any(i["id"]==item for i in request("ajax/spesa_verifica.php?week_start=2026-09-28",family="family-b")["items"])
    foreign_key=next(t["key"] for t in request("ajax/spesa_verifica.php?week_start=2026-09-28",family="family-b")["targets"] if t["id_piatto_snapshot"])
    assert not api("spesa_verifica.php",{"week_start":"2026-09-28","operazioni":[{"azione":"associa","id":item,"target_keys":[foreign_key]}],"dry_run":True},status=422)["success"]
    # New association on a forecast does not generate rows during read or preview.
    planned_week="2026-10-12"
    assert sql(f"SELECT COUNT(*) FROM menu_cene_settimanale WHERE id_famiglia=101 AND week_start='{planned_week}'")=="0"
    planned=next(t for t in api("spesa_verifica.php?week_start="+planned_week)["targets"] if t["id_piatto_snapshot"])
    payload={"week_start":planned_week,"operazioni":[{"azione":"associa","id":item,"target_keys":[planned["key"]]}]}
    p=api("spesa_verifica.php",dict(payload,dry_run=True))
    assert api("spesa_verifica.php",dict(payload,expected_hash=p["expected_hash"]),"pr4-spesa-forecast-01")["success"]
    assert sql(f"SELECT COUNT(*) FROM menu_cene_settimanale WHERE id_famiglia=101 AND week_start='{planned_week}'")=="0"
    # The new explicit generation must attach the same forecast association
    # without changing products, quantities or the relational master.
    forecast=api("menu_cene.php?week_start="+planned_week)
    master_before=api("menu_cene_master.php")
    groceries_before=sql("SELECT * FROM lista_spesa ORDER BY id")
    generation={"ambito":"settimana","week_start":planned_week,"operazioni":[],"genera":True}
    preview=api("menu_cene_modifica.php",dict(generation,dry_run=True))["anteprima"]
    assert preview["da_salvare"] and not preview["modificato"] and len(preview["giorni_da_generare"])==5
    assert preview["giorni_conservati"]==[]
    mcp_preview=mcp("anteprima_generazione_menu_cene",{"week_start":planned_week})["anteprima"]
    assert mcp_preview==preview
    assert sql(f"SELECT COUNT(*) FROM menu_cene_settimanale WHERE id_famiglia=101 AND week_start='{planned_week}'")=="0"
    denied=request("api/mcp.php",headers=api_headers,payload={"jsonrpc":"2.0","id":9,"method":"tools/call",
        "params":{"name":"genera_menu_cene","arguments":{"week_start":planned_week,"expected_hash":preview["expected_hash"],"request_id":"generation-no-consent","confirm":False}}})
    assert "error" in denied
    assert not api("menu_cene_modifica.php",generation,"generation-no-hash",422)["success"]
    generated=mcp("genera_menu_cene",{"week_start":planned_week,"expected_hash":preview["expected_hash"],
        "confirm":True,"request_id":"generation-confirm-01"})
    assert generated["aggiornato"] and len(generated["giorni_generati"])==5
    saved=api("menu_cene.php?week_start="+planned_week)
    assert all(r["origine"]=="salvato" for r in saved["items"])
    assert [r["piatto"] for r in saved["items"]]==[r["piatto"] for r in forecast["items"]]
    assert saved["collegamenti"]==forecast["collegamenti"]
    assert api("menu_cene_master.php")==master_before
    assert sql("SELECT * FROM lista_spesa ORDER BY id")==groceries_before
    assert not api("menu_cene_modifica.php",dict(generation,expected_hash=preview["expected_hash"]),"generation-stale-01",409)["success"]
    no_op=mcp("anteprima_generazione_menu_cene",{"week_start":planned_week})["anteprima"]
    assert not no_op["da_salvare"] and len(no_op["giorni_conservati"])==5
    result=mcp("genera_menu_cene",{"week_start":planned_week,"expected_hash":no_op["expected_hash"],"confirm":True,"request_id":"generation-no-op-01"})
    assert not result["aggiornato"] and result["giorni_generati"]==[]
    assert sql(f"SELECT COUNT(*) FROM menu_cene_settimanale WHERE id_famiglia=101 AND week_start='{planned_week}'")=="5"
    row=next(i for i in api("spesa.php")["items"] if i["id"]==item)
    assert len(row["associazioni"])==3 and any(a["week_start"]==planned_week and a["id_menu_piatto"] is not None for a in row["associazioni"])
    payload={"ambito":"settimana","week_start":"2026-09-28","operazioni":[{"azione":"scambia","giorno":"Lunedì","altro_giorno":"Martedì"}]}
    p=api("menu_cene_modifica.php",dict(payload,dry_run=True))["anteprima"]
    assert api("menu_cene_modifica.php",dict(payload,expected_hash=p["expected_hash"]),"pr4-swap-00000001")["success"]
    row=next(i for i in api("spesa.php")["items"] if i["id"]==item)
    assert any(a["id_piatto_snapshot"]==did and a["giorno"]=="Martedì" and a["stato"]=="associato" for a in row["associazioni"])
    payload["operazioni"]=[{"azione":"sostituisci","giorno":"Martedì","piatto":"Nuovo PR4"}]
    p=api("menu_cene_modifica.php",dict(payload,dry_run=True))["anteprima"]
    assert api("menu_cene_modifica.php",dict(payload,expected_hash=p["expected_hash"]),"pr4-replace-000001")["success"]
    view=api(verify)
    assert any(r["item"]["id"]==item and r["associazione"]["id_piatto_snapshot"]==did for r in view["da_rivedere"])
    row=next(i for i in view["items"] if i["id"]==item)
    assert row["quantita"]=="1 kg" and len(row["associazioni"])==3
    # Legacy clients cannot silently write textual associations in preview or commit.
    legacy_payload={"items":[{"nome":"Non salvare","associazioni":[{"giorno":"Martedì","piatto":"Nuovo PR4"}]}]}
    before_legacy=sql("SELECT * FROM lista_spesa")
    assert not api("spesa.php",dict(legacy_payload,dry_run=True),status=422)["success"]
    assert not api("spesa.php",legacy_payload,"pr4-old-rejected-01",422)["success"]
    legacy_update={"items":[{"id":item,"associazioni":legacy_payload["items"][0]["associazioni"]}]}
    assert not api("spesa_associazioni.php",dict(legacy_update,dry_run=True),status=410)["success"]
    assert not api("spesa_associazioni.php",legacy_update,"pr4-old-rejected-02",410)["success"]
    for tool,params in [("anteprima_spesa",{"payload":legacy_payload}),("anteprima_associazioni_spesa",{"payload":legacy_update})]:
        reply=request("api/mcp.php",headers=api_headers,payload={"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":tool,"arguments":params}})
        assert reply["result"]["isError"], reply
    assert sql("SELECT * FROM lista_spesa")==before_legacy
    missing_keys={"week_start":"2026-09-28","operazioni":[{"azione":"crea","campi":{"nome":"Non salvare","note":"Nuovo PR4, Martedì"}}]}
    assert not api("spesa_verifica.php",dict(missing_keys,dry_run=True),status=422)["success"]
    # New generic notes are annotations, while pre-existing notes remain suggestions.
    legacy=api("spesa.php",{"items":[{"nome":"Storico PR4","note":"Nuovo PR4, Martedì"}]},"pr4-legacy-000001",201)["ids"][0]
    view=api(verify);new=next(t for t in view["targets"] if t["nome_piatto"]=="Nuovo PR4")
    assert not any(i["id"]==legacy for i in new["storici"]+new["items"])
    assert any(i["id"]==legacy for i in view["generici"])
    # Simulate the pre-relational historic row, which deliberately has no explicit association.
    sql(f"UPDATE lista_spesa SET associazioni_esplicite=0 WHERE id={int(legacy)}")
    view=api(verify);new=next(t for t in view["targets"] if t["nome_piatto"]=="Nuovo PR4")
    assert any(i["id"]==legacy for i in new["storici"]) and not any(i["id"]==legacy for i in new["items"])
    # Relink current week to a free text target; other weeks remain unchanged.
    payload={"week_start":"2026-09-28","operazioni":[{"azione":"associa","id":item,"target_keys":[new["key"],free["key"]]}]}
    p=api("spesa_verifica.php",dict(payload,dry_run=True))
    assert api("spesa_verifica.php",dict(payload,expected_hash=p["expected_hash"]),"pr4-reassign-00001")["success"]
    row=next(i for i in api("spesa.php")["items"] if i["id"]==item)
    assert len(row["associazioni"])==3 and all(a["stato"]=="associato" for a in row["associazioni"])
    payload={"week_start":"2026-09-28","operazioni":[{"azione":"crea","campi":{"nome":"Rollback PR4"},"target_keys":[new["key"]]}]}
    p=api("spesa_verifica.php",dict(payload,dry_run=True))
    sql("CREATE TRIGGER fail_spesa_assoc BEFORE INSERT ON lista_spesa_associazioni FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='forced rollback'")
    assert not api("spesa_verifica.php",dict(payload,expected_hash=p["expected_hash"]),"pr4-rollback-0001",500)["success"]
    sql("DROP TRIGGER fail_spesa_assoc")
    assert not any(i["nome"]=="Rollback PR4" for i in api("spesa.php")["items"])
    for idx,id in enumerate([item,legacy]):
        payload={"azione":"elimina","id":id}
        p=api("spesa_modifica.php",dict(payload,dry_run=True))
        assert api("spesa_modifica.php",dict(payload,expected_hash=p["expected_hash"]),f"pr4-cleanup-000{idx}")["success"]
    assert sql("SELECT * FROM lista_spesa")==groceries
    print("OK: PR4 verifica, previsioni, condivisione, scambio, sostituzione, storico, rollback, isolamento REST/MCP")
    # Materialize a partially saved week crossing the calendar year. A stale
    # preview must not override a day saved in the meantime, even if its dish
    # equals the forecast. A new preview leaves the existing text and note intact.
    partial="2027-01-18"
    generation={"ambito":"settimana","week_start":partial,"operazioni":[],"genera":True}
    assert not api("menu_cene_modifica.php",dict(generation,week_start="2027-01-19",dry_run=True),status=422)["success"]
    assert not api("menu_cene_modifica.php",{"ambito":"master","stagione":"Invernale","settimana_ciclo":2,"operazioni":[],"genera":True,"dry_run":True},status=422)["success"]
    assert not api("menu_cene_modifica.php",dict(generation,operazioni=[{"azione":"sostituisci","giorno":"Lunedì","piatto":"Non generare"}],dry_run=True),status=422)["success"]
    first=api("menu_cene_modifica.php",dict(generation,dry_run=True))["anteprima"]
    assert len(first["giorni_da_generare"])==5
    row_id=int(sql(f"INSERT INTO menu_cene_settimanale(id_famiglia,week_start,giorno,piatto,note) VALUES(101,'{partial}','Lunedì','Cena personalizzata','Nota da conservare'); SELECT LAST_INSERT_ID()"))
    before=sql(f"SELECT * FROM menu_cene_settimanale WHERE id={row_id}")
    other=sql(f"SELECT * FROM menu_cene_settimanale WHERE id_famiglia=202 AND week_start='{partial}'")
    assert not api("menu_cene_modifica.php",dict(generation,expected_hash=first["expected_hash"]),"generation-part-stale",409)["success"]
    preview=api("menu_cene_modifica.php",dict(generation,dry_run=True))["anteprima"]
    assert preview["giorni_conservati"]==["Lunedì"] and len(preview["giorni_da_generare"])==4
    result=api("menu_cene_modifica.php",dict(generation,expected_hash=preview["expected_hash"]),"generation-partial-01")
    assert result["aggiornato"] and len(result["giorni_generati"])==4
    assert sql(f"SELECT * FROM menu_cene_settimanale WHERE id={row_id}")==before
    assert sql(f"SELECT * FROM menu_cene_settimanale WHERE id_famiglia=202 AND week_start='{partial}'")==other
    assert sql(f"SELECT COUNT(*) FROM menu_cene_settimanale WHERE id_famiglia=101 AND week_start='{partial}'")=="5"
    assert not api("menu_cene_modifica.php",dict(generation,expected_hash=preview["expected_hash"]),"generation-partial-01",409)["success"]
    print("OK: generazione REST/MCP, giorni mancanti, note, hash, associazioni e nessun duplicato")
    # Seven-day, three-meal planning: reads do not create optional slots.
    meals_week="2027-02-01"
    def count_meals():
        return int(sql(f"SELECT COUNT(*) FROM menu_cene_settimanale WHERE id_famiglia=101 AND week_start='{meals_week}'"))
    assert count_meals()==0
    full=mcp("leggi_menu_settimanale",{"week_start":meals_week,"pasti":"tutti"})
    assert len(full["items"])==21 and sum(r["origine"]=="previsto_master" for r in full["items"])==5
    assert sum(r["origine"]=="non_pianificato" for r in full["items"])==16
    assert len(api("menu_cene.php?week_start="+meals_week)["items"])==5 and count_meals()==0
    catalog=next(r for r in api("menu_catalogo.php")["piatti"] if int(r["attivo"])==1)
    for meal in ["colazione","pranzo"]:
        payload={"ambito":"settimana","week_start":meals_week,"pasto":meal,"operazioni":[
            {"azione":"sostituisci","giorno":"Lunedì","id_piatto":int(catalog["id_piatto"])}]}
        p=mcp("anteprima_modifica_menu_cene",{"payload":payload})["anteprima"]
        assert p["pasto"]==meal and len(p["modifiche"])==1
        assert mcp("modifica_menu_cene",{"payload":dict(payload,expected_hash=p["expected_hash"]),
                    "confirm":True,"request_id":"meals-insert-"+meal+"-01"})["aggiornato"]
    assert count_meals()==2
    before=api("spesa_verifica.php?week_start="+meals_week)
    breakfast=next(t for t in before["targets"] if t["pasto"]=="colazione" and t["tipo"]=="principale")
    lunch=next(t for t in before["targets"] if t["pasto"]=="pranzo" and t["tipo"]=="principale")
    dinner_condiment=next(t for t in before["targets"] if t["pasto"]=="cena" and t["giorno"]=="Lunedì" and t["tipo"]=="altro")
    assert breakfast["nome_piatto"]==lunch["nome_piatto"] and breakfast["key"]!=lunch["key"]
    old_key=sha256(json.dumps([meals_week,"Lunedì","altro",65535,"Condimenti",None],ensure_ascii=False,separators=(",",":")).encode()).hexdigest()
    assert dinner_condiment["key"]==old_key
    payload={"week_start":meals_week,"operazioni":[{"azione":"crea","campi":{"nome":"Ingrediente pasti fase1","quantita":"2"},"target_keys":[breakfast["key"],lunch["key"]]}]}
    p=api("spesa_verifica.php",dict(payload,dry_run=True))
    meals_item=api("spesa_verifica.php",dict(payload,expected_hash=p["expected_hash"]),"meals-shopping-0001")["ids"][0]
    generation=mcp("anteprima_generazione_menu_cene",{"week_start":meals_week})["anteprima"]
    assert len(generation["giorni_da_generare"])==5
    assert mcp("genera_menu_cene",{"week_start":meals_week,"expected_hash":generation["expected_hash"],"confirm":True,"request_id":"meals-generate-0001"})["aggiornato"]
    assert count_meals()==7
    payload={"ambito":"settimana","week_start":meals_week,"pasto":"pranzo","operazioni":[{"azione":"scambia","giorno":"Lunedì","altro_giorno":"Sabato"}]}
    p=api("menu_cene_modifica.php",dict(payload,dry_run=True))["anteprima"]
    assert api("menu_cene_modifica.php",dict(payload,expected_hash=p["expected_hash"]),"meals-swap-000001")["aggiornato"]
    item=next(i for i in api("spesa.php")["items"] if i["id"]==meals_item)
    assert {(a["giorno"],a["pasto"],a["stato"]) for a in item["associazioni"]}=={("Lunedì","colazione","associato"),("Sabato","pranzo","associato")}
    form={"id":"","week_start":meals_week,"giorno_slot":"Domenica","pasto":"cena","revision":"nuovo","piatto":"Cena weekend","note":"Nota weekend"}
    assert request("ajax/update_menu_cena.php",family="family-a",form=form)["success"]
    assert not request("ajax/update_menu_cena.php",family="family-a",form=form,status=409)["success"]
    view=request("ajax/get_menu_cene.php?week_start="+meals_week+"&pasti=tutti",family="family-a")
    assert len(view["items"])==21 and next(i for i in view["items"] if i["giorno"]=="Domenica" and i["pasto"]=="cena")["note"]=="Nota weekend"
    assert len(request("ajax/get_menu_cene.php?week_start="+meals_week,family="family-a")["items"])==5
    assert sql(f"SELECT COUNT(*) FROM menu_cene_settimanale WHERE id_famiglia=202 AND week_start='{meals_week}'")=="0"
    assert any(r["pasto"]=="pranzo" for r in request("ajax/export_menu_spesa.php?week_start="+meals_week+"&pasti=tutti",family="family-a")["menu"])
    payload={"azione":"elimina","id":meals_item}
    p=api("spesa_modifica.php",dict(payload,dry_run=True))
    assert api("spesa_modifica.php",dict(payload,expected_hash=p["expected_hash"]),"meals-cleanup-0001")["success"]
    assert sql("SELECT * FROM lista_spesa")==groceries
    print("OK: 21 slot, cene automatiche, pasti manuali, chiavi storiche, associazioni distinte, scambi e weekend")
    # Breakfast master is independently editable; REST/MCP read forecasts without writing.
    breakfast_week="2027-03-01"
    dinner_before=api("menu_cene_master.php")["master"]
    master=mcp("leggi_menu_master_colazioni")["master"]
    assert master["pasto"]=="colazione" and len(master["stagioni"]["Invernale"]["1"])==7
    assert all(not x["cena"] and not x["contorno"] for season in master["stagioni"].values()
               for week in season.values() for x in week.values())
    assert sql("SELECT COUNT(*) FROM menu_colazioni_master WHERE id_famiglia=101")=="0"
    w=api("menu_cene.php?week_start="+breakfast_week+"&pasti=tutti")
    cycle=w["plan"]["settimana_ciclo"]; season=w["plan"]["stagione"]
    assert all(i["origine"]=="non_pianificato" for i in w["items"] if i["pasto"]=="colazione")
    current=api("menu_cene_modifica.php",{"ambito":"settimana","week_start":breakfast_week,"pasto":"colazione",
        "operazioni":[{"azione":"sostituisci","giorno":"Lunedì","piatto":"Colazione manuale da conservare"}],"dry_run":True})["anteprima"]
    payload={"ambito":"settimana","week_start":breakfast_week,"pasto":"colazione",
        "operazioni":[{"azione":"sostituisci","giorno":"Lunedì","piatto":"Colazione manuale da conservare"}]}
    assert api("menu_cene_modifica.php",dict(payload,expected_hash=current["expected_hash"]),"breakfast-manual-001")["aggiornato"]
    payload={"ambito":"master","pasto":"colazione","stagione":season,"settimana_ciclo":cycle,"operazioni":[
        {"azione":"sostituisci","giorno":"Lunedì","piatto":"Master non sovrascrivere"},
        {"azione":"sostituisci","giorno":"Martedì","piatto":"Yogurt e avena test"},
        {"azione":"sostituisci","giorno":"Sabato","piatto":"Kefir test"},
        {"azione":"sostituisci","giorno":"Domenica","piatto":"Colazione domenica test"}]}
    preview=mcp("anteprima_modifica_menu_cene",{"payload":payload})["anteprima"]
    assert preview["pasto"]=="colazione" and len(preview["modifiche"])==4
    assert sql("SELECT COUNT(*) FROM menu_colazioni_master WHERE id_famiglia=101")=="0"
    assert mcp("modifica_menu_cene",{"payload":dict(payload,expected_hash=preview["expected_hash"]),
        "confirm":True,"request_id":"breakfast-master-0001"})["aggiornato"]
    assert api("menu_cene_master.php")["master"]==dinner_before
    assert mcp("leggi_menu_master_colazioni")["master"]["stagioni"][season][str(cycle)]["Sabato"]["cena"]=="Kefir test"
    assert sql("SELECT COUNT(*) FROM menu_colazioni_master WHERE id_famiglia=202")=="0"
    forecast=api("menu_cene.php?week_start="+breakfast_week+"&pasti=tutti")["items"]
    assert next(i for i in forecast if i["pasto"]=="colazione" and i["giorno"]=="Sabato")["origine"]=="previsto_master"
    forecast_target=next(t for t in api("spesa_verifica.php?week_start="+breakfast_week)["targets"] if t["pasto"]=="colazione" and t["nome_piatto"]=="Kefir test")
    assert forecast_target["origine"]=="previsto_master"
    args={"week_start":breakfast_week,"pasto":"colazione"}
    plan=mcp("anteprima_generazione_menu_cene",args)["anteprima"]
    assert [i["giorno"] for i in plan["giorni_da_generare"]]==["Martedì","Sabato","Domenica"]
    assert plan["giorni_conservati"]==["Lunedì"] and len(plan["giorni_non_configurati"])==3
    assert sql(f"SELECT COUNT(*) FROM menu_cene_settimanale WHERE id_famiglia=101 AND week_start='{breakfast_week}'")=="1"
    result=mcp("genera_menu_cene",dict(args,expected_hash=plan["expected_hash"],confirm=True,request_id="breakfast-generate-01"))
    assert result["giorni_generati"]==["Martedì","Sabato","Domenica"]
    assert sql(f"SELECT COUNT(*) FROM menu_cene_settimanale WHERE id_famiglia=101 AND week_start='{breakfast_week}'")=="4"
    assert not mcp("anteprima_generazione_menu_cene",args)["anteprima"]["da_salvare"]
    view=api("menu_cene.php?week_start="+breakfast_week+"&pasti=tutti")
    assert next(i for i in view["items"] if i["pasto"]=="colazione" and i["giorno"]=="Lunedì")["piatto"]=="Colazione manuale da conservare"
    saved_target=next(t for t in api("spesa_verifica.php?week_start="+breakfast_week)["targets"] if t["pasto"]=="colazione" and t["nome_piatto"]=="Kefir test")
    assert saved_target["key"]==forecast_target["key"] and saved_target["origine"]=="salvato"
    # Web configuration uses the same master + revision protection as MCP.
    config=request("ajax/menu_cene_config.php?kind=colazioni",family="family-a")
    assert config["data"]==mcp("leggi_menu_master_colazioni")["master"]
    config["data"]["stagioni"][season][str(cycle)]["Domenica"]["cena"]="Domenica aggiornata"
    form={"kind":"colazioni","csrf_token":"test-csrf","revision":config["revision"],"json":json.dumps(config["data"])}
    assert request("ajax/menu_cene_config.php",family="family-a",form=form)["success"]
    assert not request("ajax/menu_cene_config.php",family="family-a",form=form,status=409)["success"]
    assert next(i for i in api("menu_cene.php?week_start="+breakfast_week+"&pasti=tutti")["items"] if i["pasto"]=="colazione" and i["giorno"]=="Domenica")["piatto"]=="Colazione domenica test"
    next_cycle=(datetime.fromisoformat(breakfast_week).date()+timedelta(days=28)).isoformat()
    # Old web endpoint remains compatible; combined API generation since phase 3.
    form={"week_start":next_cycle,"csrf_token":"test-csrf","mode":"preview"}
    plan=request("ajax/menu_colazioni_genera.php",family="family-a",form=form)["anteprima"]
    assert plan["da_salvare"] and len(plan["giorni_da_generare"])==4
    assert not request("ajax/menu_colazioni_genera.php",family="family-a",form=dict(form,mode="confirm",expected_hash="0"*64),status=409)["success"]
    assert not request("ajax/menu_colazioni_genera.php",family="family-a",form=dict(form,csrf_token="invalid"),status=403)["success"]
    args={"week_start":next_cycle,"pasto":"tutti"}
    combined=mcp("anteprima_generazione_menu_cene",args)["anteprima"]
    assert len(combined["giorni_da_generare"])==9
    assert {i["pasto"] for i in combined["giorni_da_generare"]}=={"cena","colazione"}
    assert sql(f"SELECT COUNT(*) FROM menu_cene_settimanale WHERE id_famiglia=101 AND week_start='{next_cycle}'")=="0"
    done=mcp("genera_menu_cene",dict(args,expected_hash=combined["expected_hash"],confirm=True,request_id="all-meals-generate-01"))
    assert len(done["giorni_generati"])==9 and {i["pasto"] for i in done["giorni_generati"]}=={"cena","colazione"}
    assert not mcp("anteprima_generazione_menu_cene",args)["anteprima"]["da_salvare"]
    # Delete a forecast before web opening. An empty override must never be regenerated.
    auto_week="2027-01-04"
    payload={"ambito":"settimana","week_start":auto_week,"pasto":"colazione","operazioni":[{"azione":"elimina","giorno":"Martedì"}]}
    p=api("menu_cene_modifica.php",dict(payload,dry_run=True))["anteprima"]
    assert p["modifiche"][0]["prima"]=="Yogurt e avena test" and p["modifiche"][0]["dopo"]==""
    assert api("menu_cene_modifica.php",dict(payload,expected_hash=p["expected_hash"]),"breakfast-empty-override")["aggiornato"]
    stale=mcp("anteprima_generazione_menu_cene",{"week_start":auto_week,"pasto":"tutti"})["anteprima"]
    with ThreadPoolExecutor(max_workers=2) as pool:
        results=list(pool.map(lambda family:request("ajax/get_menu_cene.php?week_start="+auto_week+"&pasti=tutti",family=family),["family-a","family-a2"]))
    assert all(r["success"] for r in results)
    assert sum(len(r["colazioni_generate"]) for r in results)==3
    for r in results:
        slots=[i for i in r["items"] if i["pasto"]=="colazione"]
        assert len(slots)==7
        assert next(i for i in slots if i["giorno"]=="Martedì")["piatto"]==""
        assert next(i for i in slots if i["giorno"]=="Sabato")["piatto"]=="Kefir test"
    assert not api("menu_cene_modifica.php",{"ambito":"settimana","week_start":auto_week,"pasto":"tutti","genera":True,"operazioni":[],"expected_hash":stale["expected_hash"]},"all-meals-stale-0001",status=409)["success"]
    assert sql(f"SELECT COUNT(*) FROM menu_cene_settimanale WHERE id_famiglia=101 AND week_start='{auto_week}' AND pasto='colazione'")=="4"
    assert request("ajax/get_menu_cene.php?week_start="+auto_week+"&pasti=tutti",family="family-a")["colazioni_generate"]==[]
    assert sql(f"SELECT COUNT(*) FROM menu_cene_settimanale WHERE id_famiglia=101 AND week_start='{auto_week}' AND pasto='pranzo'")=="0"
    assert sql(f"SELECT COUNT(*) FROM menu_cene_settimanale WHERE id_famiglia=202 AND week_start='{auto_week}' AND pasto='colazione'")=="0"
    assert sql("SELECT * FROM lista_spesa")==groceries
    print("OK: master colazioni, previsioni, MCP tutti, generazione automatica concorrente, override vuoto, spesa e storico")
    if os.environ.get("GF_MENU_BROWSER"):
        subprocess.run(["node", str(Path(__file__).with_name("breakfast_browser.cjs"))], check=True)
    # Home: calendario familiare, turni, spesa e lettura del menù senza generazione.
    today=datetime.now(ZoneInfo("Europe/Rome")).date()
    yesterday=today-timedelta(days=1)
    tomorrow=today+timedelta(days=1)
    event_a=int(sql(f"INSERT INTO eventi(titolo,data_evento,ora_evento) VALUES('Home evento A & test','{today}','17:00'); SELECT LAST_INSERT_ID()"))
    event_span=int(sql(f"INSERT INTO eventi(titolo,data_evento,data_fine) VALUES('Home evento plurimo','{yesterday}','{tomorrow}'); SELECT LAST_INSERT_ID()"))
    event_b=int(sql(f"INSERT INTO eventi(titolo,data_evento,ora_evento) VALUES('Home riservato B','{today}','09:00'); SELECT LAST_INSERT_ID()"))
    event_future=int(sql(f"INSERT INTO eventi(titolo,data_evento) VALUES('Home evento futuro','{tomorrow}'); SELECT LAST_INSERT_ID()"))
    sql(f"INSERT INTO eventi_eventi2famiglie(id_evento,id_famiglia) VALUES({event_a},101),({event_span},101),({event_b},202),({event_future},101)")
    shift_type=int(sql("INSERT INTO turni_tipi(descrizione,ora_inizio,ora_fine,colore_bg) VALUES('Home turno A','07:00:00','14:00:00','#112233'); SELECT LAST_INSERT_ID()"))
    shift=int(sql(f"INSERT INTO turni_calendario(id_famiglia,data,ora_inizio,ora_fine,id_tipo) VALUES(101,'{today}','00:00:00','00:00:00',{shift_type}); SELECT LAST_INSERT_ID()"))
    sql("INSERT INTO lista_spesa(id_famiglia,nome,checked) VALUES(101,'Home prodotto acquistato',1),(101,'Home prodotto mancante',0),(202,'Home prodotto B',0)")
    snapshot=sql("SELECT * FROM menu_cene_settimanale ORDER BY id")
    home_a=request("index.php",family="family-a",raw=True)
    home_b=request("index.php",family="family-b",raw=True)
    assert 'id="homeDashboard"' in home_a and 'id="homeDinner"' in home_a
    assert "Home evento A &amp; test" in home_a and "Home evento plurimo" in home_a and "Home turno A" in home_a
    assert "07:00–14:00" in home_a and "17:00" in home_a
    assert home_a.index("Home evento plurimo") < home_a.index("Home turno A") < home_a.index("Home evento A &amp; test")
    assert "Home riservato B" not in home_a and "Home evento futuro" not in home_a
    assert "Home riservato B" in home_b and "Home evento A" not in home_b and "Home turno A" not in home_b
    for family,html in [(101,home_a),(202,home_b)]:
        expected=int(sql(f"SELECT COUNT(*) FROM lista_spesa WHERE id_famiglia={family} AND checked=0"))
        assert re.search(r'id="homeShoppingCount"[^>]*>\s*'+str(expected)+r'<',html)
        assert 'id="salvadanaiCarousel"' not in html and 'id="searchResults"' not in html and 'id="recentMovimenti"' not in html
        assert 'href="tutti_movimenti.php"' in html and 'href="tutti_movimenti_gestione.php"' in html
    assert sql("SELECT * FROM menu_cene_settimanale ORDER BY id")==snapshot
    # Fixed independent date for both saved and master paths, plus a weekend.
    def dinner(date):
        code='require "includes/db.php"; $conn->set_charset("utf8mb4"); require "includes/home_dashboard.php"; echo json_encode(home_dashboard_dinner($conn,101,new DateTimeImmutable($argv[1],new DateTimeZone("Europe/Rome"))));'
        return json.loads(subprocess.check_output([os.environ.get("PHP_BIN","php"),"-r",code,date],cwd=app,text=True))
    code='require "includes/home_dashboard.php"; echo home_dashboard_short_date("2027-01-05");'
    assert subprocess.check_output([os.environ.get("PHP_BIN","php"),"-r",code],cwd=app,text=True)=="05/01"
    assert dinner("2030-01-07")["source"]=="master"
    assert dinner("2030-01-12")=={"text":"","source":"none","note":""}
    assert sql("SELECT * FROM menu_cene_settimanale ORDER BY id")==snapshot
    saved_id=int(sql("INSERT INTO menu_cene_settimanale(id_famiglia,week_start,giorno,piatto,note) VALUES(101,'2030-01-07','Lunedì','Home cena salvata','Home nota giornata'); SELECT LAST_INSERT_ID()"))
    assert dinner("2030-01-07")=={"text":"Home cena salvata","source":"saved","note":"Home nota giornata"}
    sql(f"DELETE FROM menu_cene_settimanale WHERE id={saved_id}")
    sql(f"DELETE FROM eventi_eventi2famiglie WHERE id_evento IN ({event_a},{event_span},{event_b},{event_future}); DELETE FROM eventi WHERE id IN ({event_a},{event_span},{event_b},{event_future}); DELETE FROM turni_calendario WHERE id={shift}; DELETE FROM turni_tipi WHERE id={shift_type}; DELETE FROM lista_spesa WHERE nome IN ('Home prodotto acquistato','Home prodotto mancante','Home prodotto B')")
    assert sql("SELECT * FROM lista_spesa")==groceries
    print("OK: home, impegni familiari, orari, isolamento, contatore spesa, lettura menu senza scritture")
    if os.environ.get("GF_MENU_BROWSER"):
        subprocess.run(["node", str(Path(__file__).with_name("spesa_browser.cjs"))], check=True)
    assert sql("SELECT * FROM lista_spesa")==groceries
    print("OK: collegamenti settimanali, catalogo, testo storico, REST/MCP, concorrenza e rollback")
    print("OK: migrazione, attivazione, editor web, generazione concorrente, REST, MCP, isolamento, rollback e dati storici")


with ThreadingHTTPServer(("127.0.0.1", 38082), TestProxy) as server:
    tls = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    tls.load_cert_chain(temp / "tls.crt", temp / "tls.key")
    server.socket = tls.wrap_socket(server.socket, server_side=True)
    threading.Thread(target=server.serve_forever, daemon=True).start()
    try:
        run()
    finally:
        server.shutdown()

