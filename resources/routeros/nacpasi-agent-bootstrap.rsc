# NACPASI RouterOS 7 agent
# Defines functions only. No scheduler or network configuration is changed.
# Configure nacpasiToken securely before running nacpasiRun.

:global nacpasiBaseUrl "https://nacpasi.co.tz/api/mikrotik"
:global nacpasiToken

:global nacpasiRun do={
    :global nacpasiBaseUrl
    :global nacpasiToken

    :if ([:len $nacpasiToken] != 43) do={
        :error "NACPASI: Configure the 43-character router token first."
    }

    # Heartbeat
    :local version [/system resource get version]
    :local model [/system routerboard get model]
    :local heartbeatPayload ("{\"firmware_version\":\"" . $version . "\",\"router_model\":\"" . $model . "\"}")
    :local heartbeatResult [/tool fetch \
        url=($nacpasiBaseUrl . "/heartbeat") \
        http-method=post \
        http-header-field=("Authorization: Bearer " . $nacpasiToken . ",Content-Type: application/json") \
        http-data=$heartbeatPayload \
        check-certificate=yes output=user as-value]

    :if (($heartbeatResult->"status") != "finished") do={
        :error "NACPASI: Heartbeat request failed."
    }

    :local heartbeat [:deserialize from=json value=($heartbeatResult->"data")]
    :if (($heartbeat->"success") != true) do={
        :error "NACPASI: Laravel rejected heartbeat."
    }

    # Claim at most one command per run.
    :local pollResult [/tool fetch \
        url=($nacpasiBaseUrl . "/commands/poll") \
        http-method=post \
        http-header-field=("Authorization: Bearer " . $nacpasiToken . ",Content-Type: application/json") \
        http-data="{}" \
        check-certificate=yes output=user as-value]

    :if (($pollResult->"status") != "finished") do={
        :error "NACPASI: Command poll request failed."
    }

    :local poll [:deserialize from=json value=($pollResult->"data")]
    :if (($poll->"success") != true) do={
        :error "NACPASI: Laravel rejected command poll."
    }

    :local command ($poll->"command")
    :if ([:typeof $command] = "nil") do={
        :log info "NACPASI: Heartbeat OK; no pending command."
        :return
    }

    :local commandUuid ($command->"command_uuid")
    :local claimToken ($command->"claim_token")
    :local commandType ($command->"command_type")
    :local payload ($command->"payload")
    :local mac ""
    :local ip ""
    :local sessionId ""

    :local outcome "failed"
    :local message "Command type is unsupported or command validation failed."
    :local proof [:toarray ""]

    # A malformed claim cannot be acknowledged safely.
    :if (([:len $commandUuid] = 0) || ([:len $claimToken] != 64)) do={
        :error "NACPASI: Invalid command claim; refusing execution."
    }

    # Execute command. Payload validation errors become failed ACKs.
    :onerror executionError in={

        :if ([:typeof $payload] = "nil") do={
            :error "Command payload is missing."
        }

        :set mac ($payload->"client_mac")
        :set ip ($payload->"client_ip")
        :set sessionId ($payload->"wifi_session_id")

        :if (([:len $mac] != 17) || ([:len $ip] = 0)) do={
            :error "Command is missing client MAC/IP identity."
        }

        # Initial portal verification happens before a WiFi session exists.
        :if (($commandType != "verify_portal_client") && ([:len $sessionId] = 0)) do={
            :error "Command is missing WiFi session identity."
        }

        :if ($commandType = "verify_portal_client") do={
            :local hosts [/ip hotspot host find where mac-address=$mac and address=$ip]
            :if ([:len $hosts] = 0) do={
                :error "Portal device MAC/IP was not found in HotSpot hosts."
            }

            :set ($proof->"verified") true
            :set ($proof->"client_mac") $mac
            :set ($proof->"client_ip") $ip
            :set outcome "succeeded"
            :set message ""
        }

        :if ($commandType = "provision_hotspot_user") do={
            :local username ($payload->"username")
            :local payloadMac ($payload->"mac_address")
            :local credentialId ($payload->"credential_id")

            :if (($username != $mac) || ($payloadMac != $mac)) do={
                :error "Provisioning username/MAC mismatch."
            }
            :if ([:len $credentialId] = 0) do={
                :error "Missing credential reference."
            }

            :local servers [/ip hotspot find where disabled=no]
            :if ([:len $servers] = 0) do={
                :error "No enabled HotSpot server exists."
            }

            :local serverProfile [/ip hotspot get [:pick $servers 0] profile]
            :local loginBy [/ip hotspot profile get $serverProfile login-by]
            :if ([:typeof [:find $loginBy "mac"]] = "nil") do={
                :error "MAC login is not enabled in the existing HotSpot profile. No profile settings were changed."
            }

            # Provision identity only. Package limits arrive with authorize_client.
            :local profileName ("nacpasi-" . $sessionId)
            :local profileIds [/ip hotspot user profile find where name=$profileName]

            :if ([:len $profileIds] = 0) do={
                /ip hotspot user profile add \
                    name=$profileName \
                    shared-users=1
            } else={
                /ip hotspot user profile set [:pick $profileIds 0] shared-users=1
            }

            :local userIds [/ip hotspot user find where name=$mac]
            :if ([:len $userIds] = 0) do={
                /ip hotspot user add \
                    name=$mac mac-address=$mac profile=$profileName \
                    comment=("NACPASI session " . $sessionId)
            } else={
                :local existingMac [/ip hotspot user get [:pick $userIds 0] mac-address]
                :local existingComment [/ip hotspot user get [:pick $userIds 0] comment]
                :if (($existingMac != $mac) || ([:find $existingComment "NACPASI session "] != 0)) do={
                    :error "A non-NACPASI HotSpot user already uses this MAC username."
                }
                /ip hotspot user set [:pick $userIds 0] profile=$profileName mac-address=$mac
            }

            :set ($proof->"provisioned") true
            :set ($proof->"username") $mac
            :set ($proof->"client_mac") $mac
            :set ($proof->"mac_address") $mac
            :set ($proof->"client_ip") $ip
            :set outcome "succeeded"
            :set message ""
        }

        :if ($commandType = "authorize_client") do={
            :local remaining ($payload->"remaining_seconds")
            :local expiry ($payload->"expires_at_epoch")
            :if (([:typeof $remaining] != "num") || ([:typeof $expiry] != "num") || ($remaining <= 0) || ($expiry <= 0)) do={
                :error "Session has expired or has no valid expiry."
            }

            :local hosts [/ip hotspot host find where mac-address=$mac and address=$ip]
            :if ([:len $hosts] = 0) do={
                :error "Exact MAC/IP is not present in HotSpot host table."
            }

            :local users [/ip hotspot user find where name=$mac and mac-address=$mac]
            :if ([:len $users] = 0) do={
                :error "MAC-bound HotSpot user has not been provisioned."
            }

            # Apply the server-calculated remaining lifetime at authorization.
            :local profileName ("nacpasi-" . $sessionId)
            :local profileIds [/ip hotspot user profile find where name=$profileName]
            :if ([:len $profileIds] = 0) do={
                :error "NACPASI per-session HotSpot profile is missing."
            }
            :local download ($payload->"download_speed_kbps")
            :local upload ($payload->"upload_speed_kbps")
            :local dataLimit ($payload->"data_limit_bytes")

            :if (([:typeof $download] != "num") || ([:typeof $upload] != "num")) do={
                :error "Invalid authorization bandwidth limits."
            }
            :if (($download <= 0) || ($upload <= 0)) do={
                :error "Authorization bandwidth limits must be positive."
            }

            # RouterOS rate-limit order is upload/download.
            :local rateLimit ([:tostr $upload] . "k/" . [:tostr $download] . "k")

            /ip hotspot user profile set [:pick $profileIds 0] \
                rate-limit=$rateLimit \
                shared-users=1 \
                session-timeout=($remaining . "s")

            :local users [/ip hotspot user find where name=$mac and mac-address=$mac]
            :if ([:len $users] = 0) do={
                :error "MAC-bound HotSpot user disappeared before authorization."
            }

            # Apply this package's data cap; zero means unlimited.
            :if (([:typeof $dataLimit] = "num") && ($dataLimit > 0)) do={
                /ip hotspot user set [:pick $users 0] limit-bytes-total=$dataLimit
            } else={
                /ip hotspot user set [:pick $users 0] limit-bytes-total=0
            }

            # Authenticate only the exact connected device.
            /ip hotspot active login user=$mac mac-address=$mac ip=$ip

            :local activeIds [/ip hotspot active find where user=$mac and address=$ip and mac-address=$mac]
            :if ([:len $activeIds] = 0) do={
                :error "Router did not create the expected active HotSpot session."
            }

            :local activeId [:pick $activeIds 0]
            :set ($proof->"active") true
            :set ($proof->"client_mac") $mac
            :set ($proof->"client_ip") $ip
            :set ($proof->"router_session_id") $activeId
            :set outcome "succeeded"
            :set message ""
        }

        :if ($commandType = "disconnect_client") do={
            :local routerSessionId ($payload->"router_session_id")
            :if ([:len $routerSessionId] = 0) do={
                :error "Missing stored RouterOS active session ID."
            }

            # First validate the stored session identity without changing router state.
            :local activeIds [/ip hotspot active find]
            :local storedSessionFound false

            :foreach activeId in=$activeIds do={
                :if ($activeId = $routerSessionId) do={
                    :local activeUser [/ip hotspot active get $activeId user]
                    :local activeMac [/ip hotspot active get $activeId mac-address]
                    :local activeIp [/ip hotspot active get $activeId address]

                    :if (($activeUser != $mac) || ($activeMac != $mac) || ($activeIp != $ip)) do={
                        :error "Stored RouterOS session ID belongs to a different client."
                    }

                    :set storedSessionFound true
                }
            }

            # Preflight: reject any other active session for this exact MAC/IP
            # before deleting cookies or changing HotSpot state.
            :local matchingActiveIds [/ip hotspot active find where user=$mac and address=$ip and mac-address=$mac]
            :foreach matchingActiveId in=$matchingActiveIds do={
                :if ($matchingActiveId != $routerSessionId) do={
                    :error "A different active session exists for this client; refusing partial disconnect."
                }
            }

            :if (($storedSessionFound = false) && ([:len $matchingActiveIds] > 0)) do={
                :error "Stored session is absent but another matching session exists."
            }

            # Only after identity validation, remove cookies for this exact MAC.
            :local cookieIds [/ip hotspot cookie find where mac-address=$mac]
            :foreach cookieId in=$cookieIds do={
                /ip hotspot cookie remove $cookieId
            }

            :local remainingCookies [/ip hotspot cookie find where mac-address=$mac]
            :if ([:len $remainingCookies] > 0) do={
                :error "Matching HotSpot MAC-cookie remains; refusing disconnect ACK."
            }

            # Remove the validated active session. If already absent, continue
            # only if no other matching active session remains.
            :if ($storedSessionFound = true) do={
                /ip hotspot active remove $routerSessionId
            }

            # If the stored session was already absent, allow idempotency only
            # when no other active session for this exact client remains.
            :local remainingActive [/ip hotspot active find where user=$mac and address=$ip and mac-address=$mac]
            :if ([:len $remainingActive] > 0) do={
                :error "Another matching active HotSpot session remains."
            }

            # Confirm the exact stored internal ID is no longer present.
            :local remainingStoredSession false
            :foreach activeId in=[/ip hotspot active find] do={
                :if ($activeId = $routerSessionId) do={
                    :set remainingStoredSession true
                }
            }

            :if ($remainingStoredSession = true) do={
                :error "Stored RouterOS active session ID still exists."
            }

            :local userIds [/ip hotspot user find where name=$mac and mac-address=$mac]
            :foreach userId in=$userIds do={
                :local comment [/ip hotspot user get $userId comment]
                :if ([:find $comment "NACPASI session "] = 0) do={
                    /ip hotspot user remove $userId
                }
            }

            :local remainingUsers [/ip hotspot user find where name=$mac and mac-address=$mac]
            :if ([:len $remainingUsers] > 0) do={
                :error "MAC-bound HotSpot user still exists; refusing disconnect ACK."
            }

            :set ($proof->"disconnected") true
            :set ($proof->"session_active") false
            :set ($proof->"hotspot_user_removed") true
            :set ($proof->"mac_cookie_removed") true
            :set ($proof->"router_session_id") $routerSessionId
            :set ($proof->"client_mac") $mac
            :set ($proof->"client_ip") $ip
            :set outcome "succeeded"
            :set message ""
        }

    } do={
        :set outcome "failed"
        :set message [:tostr $executionError]
        :set proof [:toarray ""]
        :log error ("NACPASI: " . $commandType . " failed: " . $message)
    }

    # ACK exactly once for this claimed command.
    :local ack {
        "command_uuid"=$commandUuid;
        "claim_token"=$claimToken;
        "outcome"=$outcome;
        "message"=$message;
        "response"=$proof
    }
    :local ackBody [:serialize to=json value=$ack]
    :local ackResult [/tool fetch \
        url=($nacpasiBaseUrl . "/commands/ack") \
        http-method=post \
        http-header-field=("Authorization: Bearer " . $nacpasiToken . ",Content-Type: application/json") \
        http-data=$ackBody \
        check-certificate=yes output=user as-value]

    :if (($ackResult->"status") != "finished") do={
        :error "NACPASI: ACK request failed. Do not replay this command manually; inspect Laravel command state."
    }

    :local ackResponse [:deserialize from=json value=($ackResult->"data")]
    :if (($ackResponse->"success") != true) do={
        :error "NACPASI: Laravel did not accept the command ACK."
    }

    :log info ("NACPASI: " . $commandType . " ACK accepted: " . $outcome)
}

:log info "NACPASI: Agent functions loaded. Run nacpasiRun manually after configuration."
