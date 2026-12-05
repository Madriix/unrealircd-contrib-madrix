/* UnrealDocs — translations. English is the default; other languages fall back to English. */
window.UNREALDOCS_I18N = (function () {
	const LANGS = ["en", "fr", "de", "pl", "it", "es", "nl"];
	const NAMES = { en: "English", fr: "Français", de: "Deutsch", pl: "Polski", it: "Italiano", es: "Español", nl: "Nederlands" };

	// key: [en, fr, de, pl, it, es, nl]
	const UI = {
		lang:         ["Language", "Langue", "Sprache", "Język", "Lingua", "Idioma", "Taal"],
		filter:       ["Filter / search…  ( / )", "Filtrer / rechercher…  ( / )", "Filtern / suchen…  ( / )", "Filtruj / szukaj…  ( / )", "Filtra / cerca…  ( / )", "Filtrar / buscar…  ( / )", "Filteren / zoeken…  ( / )"],
		favs:         ["Favorites", "Favoris", "Favoriten", "Ulubione", "Preferiti", "Favoritos", "Favorieten"],
		recent:       ["Recent", "Récents", "Zuletzt angesehen", "Ostatnie", "Recenti", "Recientes", "Recent bekeken"],
		links:        ["Useful links", "Liens utiles", "Nützliche Links", "Przydatne linki", "Link utili", "Enlaces útiles", "Nuttige links"],
		forums:       ["Support forums", "Forums de support", "Support-Foren", "Fora wsparcia", "Forum di supporto", "Foros de soporte", "Supportforums"],
		bugs:         ["Bug tracker", "Bugtracker", "Bugtracker", "Zgłaszanie błędów", "Bug tracker", "Gestor de errores", "Bugtracker"],
		doxygen:      ["Module API (Doxygen)", "API des modules (Doxygen)", "Modul-API (Doxygen)", "API modułów (Doxygen)", "API dei moduli (Doxygen)", "API de módulos (Doxygen)", "Module-API (Doxygen)"],
		download:     ["Downloads", "Téléchargements", "Downloads", "Pobieranie", "Download", "Descargas", "Downloads"],
		back:         ["Back (Alt+←)", "Retour (Alt+←)", "Zurück (Alt+←)", "Wstecz (Alt+←)", "Indietro (Alt+←)", "Atrás (Alt+←)", "Terug (Alt+←)"],
		fwd:          ["Forward (Alt+→)", "Suivant (Alt+→)", "Vorwärts (Alt+→)", "Dalej (Alt+→)", "Avanti (Alt+→)", "Adelante (Alt+→)", "Vooruit (Alt+→)"],
		reader:       ["Reader", "Lecture", "Lesen", "Czytnik", "Lettura", "Lectura", "Lezen"],
		readerTitle:  ["Fast built-in reader", "Lecture rapide intégrée", "Schnelle integrierte Ansicht", "Szybki wbudowany czytnik", "Lettura rapida integrata", "Lector rápido integrado", "Snelle ingebouwde weergave"],
		site:         ["Website", "Site", "Website", "Strona", "Sito", "Sitio", "Website"],
		siteTitle:    ["Full website in an iframe", "Site complet en iframe", "Vollständige Website im iframe", "Pełna strona w ramce iframe", "Sito completo in un iframe", "Sitio completo en un iframe", "Volledige website in een iframe"],
		favAdd:       ["Add to favorites", "Ajouter aux favoris", "Zu Favoriten hinzufügen", "Dodaj do ulubionych", "Aggiungi ai preferiti", "Añadir a favoritos", "Toevoegen aan favorieten"],
		favRemove:    ["Remove from favorites", "Retirer des favoris", "Aus Favoriten entfernen", "Usuń z ulubionych", "Rimuovi dai preferiti", "Quitar de favoritos", "Verwijderen uit favorieten"],
		copy:         ["Copy link", "Copier le lien", "Link kopieren", "Kopiuj link", "Copia link", "Copiar enlace", "Link kopiëren"],
		open:         ["Open on unrealircd.org", "Ouvrir sur unrealircd.org", "Auf unrealircd.org öffnen", "Otwórz na unrealircd.org", "Apri su unrealircd.org", "Abrir en unrealircd.org", "Openen op unrealircd.org"],
		frameHint:    ["The website may refuse to be shown in an iframe.", "Le site refuse peut-être l'affichage en iframe.", "Die Website verweigert eventuell die Anzeige im iframe.", "Strona może blokować wyświetlanie w ramce iframe.", "Il sito potrebbe rifiutare la visualizzazione in un iframe.", "Es posible que el sitio no permita mostrarse en un iframe.", "De website weigert mogelijk weergave in een iframe."],
		openNewTab:   ["Open in a new tab", "Ouvrir dans un nouvel onglet", "In neuem Tab öffnen", "Otwórz w nowej karcie", "Apri in una nuova scheda", "Abrir en una pestaña nueva", "Openen in nieuw tabblad"],
		or:           ["or", "ou", "oder", "lub", "oppure", "o", "of"],
		backToReader: ["switch back to Reader mode", "revenir au mode Lecture", "zurück zur Leseansicht", "wróć do trybu czytnika", "torna alla modalità Lettura", "volver al modo Lectura", "terug naar de leesweergave"],
		loading:      ["Loading {0}…", "Chargement de {0}…", "Lade {0}…", "Wczytywanie: {0}…", "Caricamento di {0}…", "Cargando {0}…", "{0} laden…"],
		searching:    ["Searching the wiki…", "Recherche dans le wiki…", "Durchsuche das Wiki…", "Przeszukiwanie wiki…", "Ricerca nel wiki…", "Buscando en la wiki…", "Wiki doorzoeken…"],
		noResults:    ["No results in the wiki.", "Aucun résultat dans le wiki.", "Keine Treffer im Wiki.", "Brak wyników w wiki.", "Nessun risultato nel wiki.", "Sin resultados en la wiki.", "Geen resultaten in de wiki."],
		searchDown:   ["Search unavailable.", "Recherche indisponible.", "Suche nicht verfügbar.", "Wyszukiwanie niedostępne.", "Ricerca non disponibile.", "Búsqueda no disponible.", "Zoeken niet beschikbaar."],
		searchSite:   ["Search on the website", "Chercher sur le site", "Auf der Website suchen", "Szukaj na stronie", "Cerca sul sito", "Buscar en el sitio", "Zoeken op de website"],
		loadError:    ["Loading error", "Erreur de chargement", "Ladefehler", "Błąd wczytywania", "Errore di caricamento", "Error de carga", "Fout bij laden"],
		openSiteLc:   ["open on unrealircd.org", "ouvrir sur unrealircd.org", "auf unrealircd.org öffnen", "otwórz na unrealircd.org", "apri su unrealircd.org", "abrir en unrealircd.org", "openen op unrealircd.org"],
		showIframe:   ["show the website in an iframe", "afficher le site en iframe", "Website im iframe anzeigen", "pokaż stronę w ramce iframe", "mostra il sito in un iframe", "mostrar el sitio en un iframe", "website in een iframe tonen"],
		onPage:       ["On this page", "Sur cette page", "Auf dieser Seite", "Na tej stronie", "In questa pagina", "En esta página", "Op deze pagina"],
		linkPrompt:   ["Link:", "Lien :", "Link:", "Link:", "Link:", "Enlace:", "Link:"],
		enOnly:       ["", "Le contenu de la documentation est en anglais.", "Der Inhalt der Dokumentation ist auf Englisch.", "Treść dokumentacji jest w języku angielskim.", "Il contenuto della documentazione è in inglese.", "El contenido de la documentación está en inglés.", "De inhoud van de documentatie is in het Engels."],
		err_invalid_title: ["Invalid page name", "Nom de page invalide", "Ungültiger Seitenname", "Nieprawidłowa nazwa strony", "Nome pagina non valido", "Nombre de página no válido", "Ongeldige paginanaam"],
		err_not_found:     ["Page not found on the wiki", "Page introuvable sur le wiki", "Seite im Wiki nicht gefunden", "Nie znaleziono strony w wiki", "Pagina non trovata nel wiki", "Página no encontrada en la wiki", "Pagina niet gevonden in de wiki"],
		err_unreachable:   ["Cannot reach unrealircd.org", "Impossible de joindre unrealircd.org", "unrealircd.org ist nicht erreichbar", "Nie można połączyć się z unrealircd.org", "Impossibile raggiungere unrealircd.org", "No se puede acceder a unrealircd.org", "unrealircd.org is niet bereikbaar"],
	};

	// group id: [en, fr, de, pl, it, es, nl]
	const GROUPS = {
		start:    ["Getting started", "Démarrage", "Erste Schritte", "Pierwsze kroki", "Per iniziare", "Primeros pasos", "Aan de slag"],
		config:   ["Configuration", "Configuration", "Konfiguration", "Konfiguracja", "Configurazione", "Configuración", "Configuratie"],
		security: ["Security & anti-abuse", "Sécurité & anti-abus", "Sicherheit & Missbrauchsschutz", "Bezpieczeństwo i ochrona", "Sicurezza e anti-abuso", "Seguridad y antiabuso", "Beveiliging & anti-misbruik"],
		oper:     ["IRCOps & commands", "IRCOps & commandes", "IRCOps & Befehle", "IRCOpy i komendy", "IRCOp e comandi", "IRCOps y comandos", "IRCOps & commando's"],
		network:  ["Network & services", "Réseau & services", "Netzwerk & Services", "Sieć i usługi", "Rete e servizi", "Red y servicios", "Netwerk & services"],
		rpc:      ["JSON-RPC & panel", "JSON-RPC & panel", "JSON-RPC & Panel", "JSON-RPC i panel", "JSON-RPC e pannello", "JSON-RPC y panel", "JSON-RPC & paneel"],
		dev:      ["Development", "Développement", "Entwicklung", "Programowanie", "Sviluppo", "Desarrollo", "Ontwikkeling"],
	};

	// wiki page: [fr, de, pl, it, es, nl]  (English comes from catalog.php; block names like "oper { }" are not translated)
	const PAGES = {
		"Main_Page": ["Accueil de la doc", "Doku-Startseite", "Strona główna dokumentacji", "Home della documentazione", "Inicio de la documentación", "Startpagina documentatie"],
		"About_UnrealIRCd": ["À propos d'UnrealIRCd", "Über UnrealIRCd", "O UnrealIRCd", "Informazioni su UnrealIRCd", "Acerca de UnrealIRCd", "Over UnrealIRCd"],
		"What's_new_in_UnrealIRCd_6": ["Nouveautés d'UnrealIRCd 6", "Neu in UnrealIRCd 6", "Nowości w UnrealIRCd 6", "Novità di UnrealIRCd 6", "Novedades de UnrealIRCd 6", "Nieuw in UnrealIRCd 6"],
		"Installing_from_source": ["Installation (Linux/BSD/macOS)", "Installation (Linux/BSD/macOS)", "Instalacja (Linux/BSD/macOS)", "Installazione (Linux/BSD/macOS)", "Instalación (Linux/BSD/macOS)", "Installatie (Linux/BSD/macOS)"],
		"Installing_(Windows)": ["Installation (Windows)", "Installation (Windows)", "Instalacja (Windows)", "Installazione (Windows)", "Instalación (Windows)", "Installatie (Windows)"],
		"Upgrading": ["Mettre à jour", "Aktualisieren", "Aktualizacja", "Aggiornamento", "Actualizar", "Upgraden"],
		"Upgrading_from_5.x": ["Migrer depuis la 5.x", "Upgrade von 5.x", "Aktualizacja z 5.x", "Aggiornare dalla 5.x", "Actualizar desde 5.x", "Upgraden vanaf 5.x"],
		"UnrealIRCd_files_and_directories": ["Fichiers et répertoires", "Dateien und Verzeichnisse", "Pliki i katalogi", "File e directory", "Archivos y directorios", "Bestanden en mappen"],
		"Configuration": ["Configuration (vue d'ensemble)", "Konfiguration (Übersicht)", "Konfiguracja (przegląd)", "Configurazione (panoramica)", "Configuración (resumen)", "Configuratie (overzicht)"],
		"Configuration_file_syntax": ["Syntaxe du fichier", "Dateisyntax", "Składnia pliku", "Sintassi del file", "Sintaxis del archivo", "Bestandssyntaxis"],
		"Operclass_permissions": ["Permissions operclass", "Operclass-Berechtigungen", "Uprawnienia operclass", "Permessi operclass", "Permisos de operclass", "Operclass-rechten"],
		"Remote_includes": ["Includes distants", "Remote-Includes", "Zdalne include", "Include remoti", "Includes remotos", "Remote includes"],
		"Sharing_settings_between_servers": ["Partager la config entre serveurs", "Konfiguration zwischen Servern teilen", "Wspólna konfiguracja serwerów", "Condividere la config tra server", "Compartir la config entre servidores", "Configuratie delen tussen servers"],
		"Mask_item": ["Élément mask", "Mask-Element", "Element mask", "Elemento mask", "Elemento mask", "Mask-item"],
		"Authentication_types": ["Types d'authentification", "Authentifizierungstypen", "Typy uwierzytelniania", "Tipi di autenticazione", "Tipos de autenticación", "Authenticatietypes"],
		"Security": ["Sécurité (guide)", "Sicherheit (Leitfaden)", "Bezpieczeństwo (poradnik)", "Sicurezza (guida)", "Seguridad (guía)", "Beveiliging (handleiding)"],
		"Anti-flood_settings": ["Réglages anti-flood", "Anti-Flood-Einstellungen", "Ustawienia anti-flood", "Impostazioni anti-flood", "Ajustes anti-flood", "Anti-flood-instellingen"],
		"Extended_server_bans": ["Bans serveur étendus", "Erweiterte Server-Bans", "Rozszerzone bany serwerowe", "Ban server estesi", "Bans de servidor extendidos", "Uitgebreide serverbans"],
		"Reputation_score": ["Score de réputation", "Reputationswert", "Wynik reputacji", "Punteggio di reputazione", "Puntuación de reputación", "Reputatiescore"],
		"IRCOp_guide": ["Guide IRCOp", "IRCOp-Leitfaden", "Poradnik IRCOpa", "Guida IRCOp", "Guía de IRCOp", "IRCOp-handleiding"],
		"User_&_Oper_commands": ["Commandes user & oper", "Benutzer- & Oper-Befehle", "Komendy użytkownika i opera", "Comandi utente e oper", "Comandos de usuario y oper", "Gebruikers- & oper-commando's"],
		"User_modes": ["Modes utilisateur", "Benutzermodi", "Tryby użytkownika", "Modalità utente", "Modos de usuario", "Gebruikersmodi"],
		"Channel_modes": ["Modes de salon", "Kanalmodi", "Tryby kanału", "Modalità canale", "Modos de canal", "Kanaalmodi"],
		"Extended_bans": ["Bans étendus (~)", "Erweiterte Bans (~)", "Rozszerzone bany (~)", "Ban estesi (~)", "Bans extendidos (~)", "Uitgebreide bans (~)"],
		"Special_users": ["Utilisateurs spéciaux", "Spezielle Benutzer", "Specjalni użytkownicy", "Utenti speciali", "Usuarios especiales", "Speciale gebruikers"],
		"Distributing_user_load_and_doing_server_maintenance": ["Maintenance & répartition de charge", "Wartung & Lastverteilung", "Konserwacja i rozkład obciążenia", "Manutenzione e distribuzione del carico", "Mantenimiento y reparto de carga", "Onderhoud & lastverdeling"],
		"Tutorial:_Linking_servers": ["Tutoriel : relier des serveurs", "Tutorial: Server verbinden", "Poradnik: łączenie serwerów", "Tutorial: collegare i server", "Tutorial: enlazar servidores", "Handleiding: servers koppelen"],
		"Linking_UnrealIRCd_with_anope": ["Relier à Anope", "Mit Anope verbinden", "Łączenie z Anope", "Collegare ad Anope", "Enlazar con Anope", "Koppelen met Anope"],
		"Running_Tor_Onion_service_with_UnrealIRCd": ["Service Onion (Tor)", "Tor-Onion-Dienst", "Usługa Onion (Tor)", "Servizio Onion (Tor)", "Servicio Onion (Tor)", "Tor-onionservice"],
		"Modules": ["Modules", "Module", "Moduły", "Moduli", "Módulos", "Modules"],
		"UnrealIRCd_webpanel": ["Panel d'administration web", "Web-Adminpanel", "Webowy panel administracyjny", "Pannello di amministrazione web", "Panel de administración web", "Webbeheerpaneel"],
		"JSON_logging": ["Logs JSON", "JSON-Logging", "Logi JSON", "Log JSON", "Registros JSON", "JSON-logging"],
		"Log_sources": ["Sources de logs", "Log-Quellen", "Źródła logów", "Sorgenti dei log", "Fuentes de registro", "Logbronnen"],
		"Dev:Module": ["Écrire un module", "Ein Modul schreiben", "Pisanie modułu", "Scrivere un modulo", "Escribir un módulo", "Een module schrijven"],
		"Dev:Module_API": ["API des modules", "Modul-API", "API modułów", "API dei moduli", "API de módulos", "Module-API"],
		"Dev:Unreal_Architecture": ["Architecture", "Architektur", "Architektura", "Architettura", "Arquitectura", "Architectuur"],
		"Server_protocol": ["Protocole serveur", "Serverprotokoll", "Protokół serwerowy", "Protocollo server", "Protocolo de servidor", "Serverprotocol"],
		"Contributing": ["Contribuer", "Mitwirken", "Współtworzenie", "Contribuire", "Contribuir", "Bijdragen"],
	};

	let cur = "en";
	const idx = () => LANGS.indexOf(cur);
	return {
		LANGS, NAMES,
		get lang() { return cur; },
		setLang(l) { cur = LANGS.includes(l) ? l : "en"; },
		t(key, ...args) {
			const row = UI[key];
			let s = row ? (row[idx()] || row[0]) : key;
			args.forEach((a, i) => { s = s.replace("{" + i + "}", a); });
			return s;
		},
		group(id, fallback) { const r = GROUPS[id]; return r ? (r[idx()] || r[0]) : fallback; },
		page(name, fallback) {
			if (cur === "en") return fallback;
			const r = PAGES[name];
			return (r && r[idx() - 1]) || fallback;
		},
	};
})();
