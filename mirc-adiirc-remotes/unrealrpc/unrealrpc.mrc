; =====================================================================
;  unrealrpc.mrc - mIRC remote for the UnrealIRCd 6 JSON-RPC API
;  v1.0 - Published on https://github.com/Madriix/unrealircd-contrib-madrix (20261215)
; ---------------------------------------------------------------------
;  Load with: /load -rs unrealrpc.mrc   (or Alt+R > File > Load)
;
;  Local:    /rpc <command> [args]
;  On IRC:   !rpc <command> [args]   (users with access level 500)
;            /auser 500 *!*@your.trusted.host
;
;  Commands:
;    info | stats | rehash
;    users | chans | bans
;    whois <nick>
;    chan <#channel>
;    kill <nick> [reason]
;    kick <#channel> <nick> [reason]
;    topic <#channel> <text>
;    ban <type> <mask> <duration> [reason]   e.g. ban gline *@1.2.3.4 1d spam
;    unban <type> <mask>
;    <any.method> [JSON params]              e.g. spamfilter.list
;
;  Debug: /rpc.debug on  (shows the whole exchange in the @rpc window)
;
;  The full JSON of the last response is saved to rpc-last.json
;  next to this script.
; =====================================================================

; ---------- Configuration ----------
alias -l rpc.host return 127.0.0.1
alias -l rpc.port return 8600
alias -l rpc.path return /api
alias -l rpc.user return apiuser
alias -l rpc.pass return password
; TLS switches for /sockopen:
;   -ea = TLS, accept self-signed/invalid certificate (default UnrealIRCd cert)
;   -e  = TLS, require a valid certificate
alias -l rpc.tls return -ea
alias -l rpc.timeout.sec return 10
alias -l rpc.maxlen return 400
; Max number of lines a list may take in a channel (no limit locally)
alias -l rpc.maxlines return 3

; ---------- Entry points ----------
alias rpc {
  if ($1 == $null) {
    rpc.help -
    return
  }
  rpc.cmd - $me $1-
}

on 500:TEXT:!rpc*:*:{
  if ($1 != !rpc) return
  var %t = $iif($chan, $chan, $nick)
  if ($2 == $null) {
    rpc.help %t
    return
  }
  rpc.cmd %t $nick $2-
}

; ---------- Command dispatcher ----------
; rpc.cmd <target|-> <issuer> <command> [args]
alias rpc.cmd {
  var %t = $1
  var %by = $2
  var %c = $lower($3)

  if (%c == info) rpc.send %t raw rpc.info
  elseif (%c == stats) rpc.send %t raw stats.get
  elseif (%c == rehash) rpc.send %t ok server.rehash
  elseif (%c == users) rpc.send %t names user.list $rpc.obj($rpc.kn(object_detail_level,0))
  elseif (%c == chans) rpc.send %t names channel.list $rpc.obj($rpc.kn(object_detail_level,0))
  elseif (%c == bans) rpc.send %t names server_ban.list

  elseif (%c == whois) {
    if ($4 == $null) {
      rpc.say %t Usage: whois <nick>
      return
    }
    rpc.send %t sum user.get $rpc.obj($rpc.kv(nick,$4))
    hadd rpc rpc. $+ %rpc.id $+ .keys name username hostname ip realname account servername
  }

  elseif (%c == chan) {
    if ($4 == $null) {
      rpc.say %t Usage: chan <#channel>
      return
    }
    rpc.send %t sum channel.get $rpc.obj($rpc.kv(channel,$4) $+ $chr(44) $+ $rpc.kn(object_detail_level,1))
    hadd rpc rpc. $+ %rpc.id $+ .keys name num_users modes topic topic_set_by
  }

  elseif (%c == kill) {
    if ($4 == $null) {
      rpc.say %t Usage: kill <nick> [reason]
      return
    }
    set -l %why $iif($5- != $null, $5-, Killed by %by)
    rpc.send %t ok user.kill $rpc.obj($rpc.kv(nick,$4) $+ $chr(44) $+ $rpc.kv(reason,%why))
  }

  elseif (%c == kick) {
    if ($5 == $null) {
      rpc.say %t Usage: kick <#channel> <nick> [reason]
      return
    }
    set -l %why $iif($6- != $null, $6-, Kicked by %by)
    set -l %p $rpc.kv(channel,$4) $+ $chr(44) $+ $rpc.kv(nick,$5) $+ $chr(44) $+ $rpc.kv(reason,%why)
    rpc.send %t ok channel.kick $rpc.obj(%p)
  }

  elseif (%c == topic) {
    if ($5 == $null) {
      rpc.say %t Usage: topic <#channel> <text>
      return
    }
    set -l %p $rpc.kv(channel,$4) $+ $chr(44) $+ $rpc.kv(topic,$5-) $+ $chr(44) $+ $rpc.kv(set_by,%by)
    rpc.send %t ok channel.set_topic $rpc.obj(%p)
  }

  elseif (%c == ban) {
    if ($6 == $null) || (!$regex($4, /^[a-z]+$/)) {
      rpc.say %t Usage: ban <type> <mask> <duration> [reason]  (type: kline, gline, zline, gzline, shun...)
      return
    }
    set -l %why $iif($7- != $null, $7-, Banned by %by)
    set -l %p $rpc.kv(type,$4) $+ $chr(44) $+ $rpc.kv(name,$5) $+ $chr(44) $+ $rpc.kv(duration_string,$6)
    set -l %p %p $+ $chr(44) $+ $rpc.kv(reason,%why) $+ $chr(44) $+ $rpc.kv(set_by,%by)
    rpc.send %t ok server_ban.add $rpc.obj(%p)
  }

  elseif (%c == unban) {
    if ($5 == $null) {
      rpc.say %t Usage: unban <type> <mask>
      return
    }
    set -l %p $rpc.kv(type,$4) $+ $chr(44) $+ $rpc.kv(name,$5) $+ $chr(44) $+ $rpc.kv(set_by,%by)
    rpc.send %t ok server_ban.del $rpc.obj(%p)
  }

  elseif (. isin %c) rpc.send %t raw $3 $4-
  else rpc.help %t
}

alias -l rpc.help {
  rpc.say $1 Commands: info stats rehash users chans bans whois chan kill kick topic ban unban
  rpc.say $1 Or any API method: <method> [JSON params]  e.g. spamfilter.list
}

; ---------- JSON helpers ----------
alias -l rpc.js return " $+ $replace($strip($1-), \, \\, ", \") $+ "
alias -l rpc.kv return $rpc.js($1) $+ : $+ $rpc.js($2)
alias -l rpc.kn return $rpc.js($1) $+ : $+ $2
alias -l rpc.obj return $chr(123) $+ $1 $+ $chr(125)

; ---------- Send the request ----------
; rpc.send <target|-> <raw|ok|names|sum> <method> [JSON params]
alias rpc.send {
  var %target = $1
  var %mode = $2
  var %method = $3
  set -l %params $4-

  if (!$regex(%method, /^[A-Za-z0-9_.]+$/)) {
    rpc.say %target Error: invalid method name.
    return
  }
  if (%params == $null) set -l %params $chr(123) $+ $chr(125)

  inc %rpc.id
  var %sock = rpc. $+ %rpc.id

  set -l %json $chr(123) $+ "jsonrpc":"2.0","id": $+ %rpc.id $+ ,"method":" $+ %method $+ ","params": $+ %params $+ $chr(125)

  hadd -m rpc %sock $+ .body %json
  hadd rpc %sock $+ .target %target
  hadd rpc %sock $+ .mode %mode

  rpc.dbg %sock >> sockopen $rpc.tls %sock $rpc.host $rpc.port
  rpc.dbg %sock >> %json
  sockopen $rpc.tls %sock $rpc.host $rpc.port
  .timer $+ %sock 1 $rpc.timeout.sec rpc.timeout %sock
}

on *:SOCKOPEN:rpc.*:{
  rpc.dbg $sockname sockopen: sockerr= $+ $sockerr wsmsg= $+ $sock($sockname).wsmsg
  if ($sockerr) {
    rpc.reply $sockname Error: cannot connect to $rpc.host $+ : $+ $rpc.port ( $+ $sock($sockname).wsmsg $+ )
    rpc.cleanup $sockname
    return
  }
  bset -t &body 1 $hget(rpc, $sockname $+ .body)

  sockwrite -n $sockname POST $rpc.path HTTP/1.0
  sockwrite -n $sockname Host: $rpc.host
  sockwrite -n $sockname Content-Type: application/json
  sockwrite -n $sockname Authorization: Basic $encode($rpc.user $+ : $+ $rpc.pass, m)
  sockwrite -n $sockname Content-Length: $bvar(&body, 0)
  sockwrite -n $sockname Connection: close
  ; Empty line ending the headers. Sent as binary because -n does not
  ; add a CRLF to a line that already ends with one.
  bset &crlf 1 13 10
  sockwrite $sockname &crlf
  sockwrite $sockname &body
  rpc.dbg $sockname >> request sent ( $+ $bvar(&body, 0) bytes, user= $+ $rpc.user $+ )
}

; ---------- Receive (accumulated as binary) ----------
on *:SOCKREAD:rpc.*:{
  if ($sockerr) {
    rpc.dbg $sockname sockread: sockerr= $+ $sockerr wsmsg= $+ $sock($sockname).wsmsg
    return
  }
  sockread &chunk
  while ($sockbr) {
    noop $hget(rpc, $sockname $+ .resp, &acc)
    bcopy &acc $calc($bvar(&acc, 0) + 1) &chunk 1 -1
    hadd -b rpc $sockname $+ .resp &acc
    rpc.dbg $sockname << $bvar(&chunk, 0) bytes received (total $bvar(&acc, 0) $+ )
    sockread &chunk
  }
  ; Finish as soon as the whole body has arrived
  var %p = $bfind(&acc, 1, 13 10 13 10)
  if (%p) {
    if ($regex($bvar(&acc, 1, $calc(%p - 1)).text, /Content-Length:\s*(\d+)/i)) {
      if ($bvar(&acc, 0) >= $calc(%p + 3 + $regml(1))) rpc.done $sockname
    }
  }
}

on *:SOCKCLOSE:rpc.*:{
  rpc.dbg $sockname connection closed by server (sockerr= $+ $sockerr $+ )
  rpc.done $sockname
}

; ---------- Parse and display the response ----------
alias -l rpc.done {
  var %s = $1
  if ($hget(rpc, %s $+ .body) == $null) return

  noop $hget(rpc, %s $+ .resp, &acc)
  var %p = $bfind(&acc, 1, 13 10 13 10)
  if (!%p) {
    rpc.reply %s Error: empty or invalid response.
    rpc.cleanup %s
    return
  }

  var %status = $gettok($bvar(&acc, 1, $calc(%p - 1)).text, 2, 32)
  if (%rpc.debug) {
    var %h = $bvar(&acc, 1, $iif(%p > 2000, 2000, $calc(%p - 1))).text
    var %i = 1
    while ($gettok(%h, %i, 10) != $null) {
      rpc.dbg %s << $remove($gettok(%h, %i, 10), $cr)
      inc %i
    }
  }
  var %start = $calc(%p + 4)
  if ($bvar(&acc, 0) >= %start) bcopy &body 1 &acc %start -1
  var %len = $bvar(&body, 0)
  if (%len > 0) set -l %head $bvar(&body, 1, $iif(%len > 4000, 4000, %len)).text
  rpc.dbg %s << body: $left(%head, 300)

  ; Save the full JSON response
  var %f = $scriptdir $+ rpc-last.json
  if ($isfile(%f)) .remove $qt(%f)
  if (%len > 0) bwrite $qt(%f) -1 -1 &body

  var %mode = $hget(rpc, %s $+ .mode)

  if (%status == 401) rpc.reply %s HTTP 401: credentials rejected (check the rpc-user block).
  elseif (%status != 200) rpc.reply %s HTTP error %status
  elseif ($regex(%head, /^\{[^{]*"error"\s*:\s*\{.*?"message"\s*:\s*"([^"]*)"/)) rpc.reply %s Error: $regml(1)

  elseif (%mode == ok) rpc.reply %s OK

  elseif (%mode == names) {
    var %max = $iif($hget(rpc, %s $+ .target) == -, 999, $rpc.maxlines)
    var %n = 0
    var %l = 0
    set -l %line
    var %a = $bfind(&body, 1, "name":").text
    while (%a) {
      var %a = $calc(%a + 8)
      var %b = $bfind(&body, %a, 34)
      if (%b <= %a) break
      inc %n
      if (%l < %max) {
        set -l %line %line $bvar(&body, %a, $calc(%b - %a)).text
        if ($len(%line) > 350) {
          inc %l
          rpc.reply %s %line
          set -l %line
        }
      }
      var %a = $bfind(&body, %b, "name":").text
    }
    if (%line != $null) && (%l < %max) rpc.reply %s %line
    rpc.reply %s Total: %n $iif(%l >= %max, (list truncated))
  }

  elseif (%mode == sum) {
    set -l %out
    var %i = 1
    var %keys = $hget(rpc, %s $+ .keys)
    while ($gettok(%keys, %i, 32)) {
      var %k = $v1
      set -l %re /" $+ %k $+ "\s*:\s*"?([^"\x2C}]*)/
      if ($regex(%head, %re)) set -l %out %out %k $+ = $+ $regml(1)
      inc %i
    }
    rpc.reply %s $left($iif(%out != $null, %out, %head), $rpc.maxlen)
  }

  elseif ($regex(%head, /"result"\s*:\s*(.*)$/)) {
    set -l %r $regml(1)
    if (%len <= 4000) set -l %r $left(%r, -1)
    rpc.reply %s $left(%r, $rpc.maxlen) $iif($len(%r) > $rpc.maxlen, [...])
  }
  else rpc.reply %s $left(%head, $rpc.maxlen)

  rpc.cleanup %s
}

; ---------- Helpers ----------
; /rpc.debug on|off  -> shows the whole exchange in the @rpc window
alias rpc.debug {
  set %rpc.debug $iif($1 == off, 0, 1)
  echo -ag [RPC] debug $iif(%rpc.debug, on (see the @rpc window), off)
}

alias -l rpc.dbg {
  if (!%rpc.debug) return
  if (!$window(@rpc)) window @rpc
  aline @rpc $time $1 $2-
}

alias rpc.timeout {
  rpc.dbg $1 timeout (socket open: $iif($sock($1), yes, no) $+ )
  if ($sock($1)) {
    rpc.reply $1 Error: no response after $rpc.timeout.sec s.
    rpc.cleanup $1
  }
}

alias -l rpc.reply {
  rpc.say $hget(rpc, $1 $+ .target) $2-
}

alias -l rpc.say {
  if ($1 == - || $1 == $null) echo -ag [RPC] $2-
  else msg $1 [RPC] $2-
}

alias rpc.cleanup {
  if ($sock($1)) sockclose $1
  .timer $+ $1 off
  if ($hget(rpc)) hdel -w rpc $1 $+ .*
}
