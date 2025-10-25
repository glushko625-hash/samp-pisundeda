---@diagnostic disable: undefined-global, need-check-nil, missing-return

script_name("MapKlad")

script_version("1.5.2") -- Cache samp nickname for HTTP payloads so admin.php always sees it; restored old imgui theme (no TableHeaderBg crash)

script_author("Beast (Fixed & Merged by AI-Assistant)")



--[[---------------------------------------------------------------------------------------

                                        ÁËÎÊ ÏÎÄÊËÞ×ÅÍÈß ÁÈÁËÈÎÒÅÊ

-----------------------------------------------------------------------------------------]]

require 'lib.moonloader'

local imgui = require 'mimgui'

local requests = require 'requests'

local dkjson = require 'dkjson'

local encoding = require 'encoding'

local sampev = require 'lib.samp.events'

local ffi = require 'ffi'

local effil = require 'effil'



encoding.default = 'CP1251'

local u8 = encoding.UTF8

local new = imgui.new



local arizona_events_ok, acef = pcall(require, 'arizona-events')



--[[---------------------------------------------------------------------------------------

                                        ÊÎÍÔÈÃÓÐÀÖÈß È ÏÅÐÅÌÅÍÍÛÅ

-----------------------------------------------------------------------------------------]]

local config = {

    apiUrl = "https://www.mapklad.site/get_points.php",

    uploadUrl = "https://mapklad.site/upload.php",

    kladUrl = "https://www.mapklad.site/klad.php",

    licUrl = "https://mapklad.site/lic.php",

    versionCheckUrl = "https://mapklad.site/mapklad_version.json",

    dataPath = getWorkingDirectory() .. "\\config\\MapKlad_Data.json",

    blacklistPath = getWorkingDirectory() .. "\\config\\MapKlad_Blacklist.json",

    treasureLogPath = getWorkingDirectory() .. "\\config\\MapKlad_TreasureLog.json"

}



local settings = {

    enabled = new.bool(true),

    markers3D = new.bool(true),

    zoneOnly = new.bool(false),

    removeFlickerZone = new.bool(true),

    drawDistance = new.int(650),

    checkDistance = new.int(10),

    blipIcon = new.int(56),

    markerRadius = new.float(1.5),

    markerDrawDistance = new.int(100),

    markerType = new.int(0), -- 0 = Ëåãêèå, 1 = Êðàñèâûå (êðóãè)

    markerColorNormal = new.float[4]{1.0, 1.0, 1.0, 1.0},

    markerColorChecked = new.float[4]{1.0, 0.2, 0.2, 1.0}

}



local state = {

    mainWindowState = new.bool(false),

    activeTab = 1,

    points = {},

    blacklist = {},

    pool = {},

    finded = {},

    lightweightMarkers = {},

    lightweightMarkersCleared = new.bool(false),

    statusMessage = "Ôàéë ñ òî÷êàìè íå çàãðóæåí.",

    lastUpdateTime = "íèêîãäà",

    pointsCount = 0,

    pointsInZoneCount = 0,

    settingsSaved = false,

    visualsClearedOnDisable = false,

    zoneActive = false,

    currentZoneCoords = {},

    diggingCompleted = false,

    digLocation = nil,

    license = {

        status = "CHECKING",

        owner = "N/A",

        key = "N/A",

        expires = 0

    },

    updateRequired = false,

    latestVersion = thisScript().version,

    selectedPointIndex = -1,

    selectedBlIndex = -1,

    treasureLogs = {},

    t_rewardMenuOpen = false,

    t_digSucceeded = false,

    t_prizeList = {},

    t_pendingSelect = nil,

    t_lastFullName = nil,

    t_lastFullNameTime = 0,

    t_currentSessionItems = {},

    t_waitingReopen = false,

    t_closeTime = 0,

    t_sessionActive = false,

    t_lastActionTime = 0,

    selectedLogDateIndex = -1,

    selectedLogSessionIndex = -1,

    lastKnownSampNick = nil

}



ffi.cdef[[

    typedef unsigned long DWORD;

    typedef int BOOL;

    BOOL GetVolumeInformationA(const char* lpRootPathName, char* lpVolumeNameBuffer, DWORD nVolumeNameSize,

        DWORD* lpVolumeSerialNumber, DWORD* lpMaximumComponentLength, DWORD* lpFileSystemFlags,

        char* lpFileSystemNameBuffer, DWORD nFileSystemNameSize);

]]



--[[---------------------------------------------------------------------------------------

                                        ÑÈÑÒÅÌÀ ØÈÔÐÎÂÀÍÈß È ÓÒÈËÈÒÛ

-----------------------------------------------------------------------------------------]]

function asyncHttpRequest(method, url, args, resolve, reject)

    local request_thread = effil.thread(function (method, url, args)

        local requests = require 'requests'

        local result, response = pcall(requests.request, method, url, args)

        if result then

            response.json, response.xml = nil, nil

            return true, response

        else

            return false, response

        end

    end)(method, url, args)

    if not resolve then resolve = function() end end

    if not reject then reject = function() end end

    lua_thread.create(function()

        local runner = request_thread

        while true do

            local status, err = runner:status()

            if not err then

                if status == 'completed' then

                    local result, response = runner:get()

                    if result then resolve(response) else reject(response) end

                    return

                elseif status == 'canceled' then return reject(status) end

            else return reject(err) end

            wait(0)

        end

    end)

end



local jsoncfg = {

    save = function(data, path) 

        if type(data) ~= "table" then return end 

        local json_data = dkjson.encode(data, { indent = true }) 

        local encrypted_data = {} 

        local xor_key = "MapKladKey" 

        for i = 1, #json_data do 

            local byte = string.byte(json_data, i) 

            local key_byte = string.byte(xor_key, (i - 1) % #xor_key + 1) 

            table.insert(encrypted_data, string.char(bit.bxor(byte, key_byte))) 

        end 

        encrypted_data = table.concat(encrypted_data) 

        local file = io.open(path, "wb") 

        if file then file:write(encrypted_data); file:close() end 

    end,



    load = function(path) 

        if doesFileExist(path) then 

            local file = io.open(path, "rb") 

            if not file then return nil end 

            local encrypted_data = file:read("*all") 

            file:close() 

            local decrypted_data = {} 

            local xor_key = "MapKladKey" 

            for i = 1, #encrypted_data do 

                local byte = string.byte(encrypted_data, i) 

                local key_byte = string.byte(xor_key, (i - 1) % #xor_key + 1) 

                table.insert(decrypted_data, string.char(bit.bxor(byte, key_byte))) 

            end 

            decrypted_data = table.concat(decrypted_data) 

            local ok, result = pcall(dkjson.decode, decrypted_data) 

            if ok then return result else return nil end 

        end 

        return nil 

    end

}



local b64 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/'

function base64_encode(data) 

    return ((data:gsub('.', function(x) 

        local r,b='',x:byte(); 

        for i=8,1,-1 do r=r..(b%2^i-b%2^(i-1)>0 and '1' or '0') end; 

        return r; 

    end)..'0000'):gsub('%d%d%d?%d?%d?%d?', function(x) 

        if (#x<6) then return '' end; 

        local c=0; 

        for i=1,6 do c=c+(x:sub(i,i)=='1' and 2^(6-i) or 0) end; 

        return b64:sub(c+1,c+1) 

    end)..({'','==','='})[#data%3+1]) 

end



function base64_decode(data) 

    data=string.gsub(data,'[^'..b64..'=]',''); 

    return (data:gsub('.',function(x) 

        if(x=='=')then return''end;

        local r,f='',(b64:find(x)-1);

        for i=6,1,-1 do r=r..(f%2^i-f%2^(i-1)>0 and '1' or '0')end;

        return r;

    end):gsub('%d%d%d?%d?%d?%d?%d?%d?',function(x) 

        if(#x~=8)then return''end;

        local c=0;

        for i=1,8 do c=c+(x:sub(i,i)=='1' and 2^(8-i) or 0)end;

        return string.char(c)end)) 

end



function xor_cipher(key,data) 

    local r="";

    for i=1,#data do 

        local k=string.byte(key,(i-1)%#key+1);

        local d=string.byte(data,i);

        r=r..string.char(bit.bxor(k,d)) 

    end;

    return r 

end





--[[---------------------------------------------------------------------------------------

                        ÊËÀÄÛ: ÕÅËÏÅÐÛ È ÕÐÀÍÈËÈÙÅ ËÎÃÎÂ

-----------------------------------------------------------------------------------------]]

local function t_chat(msg)

    sampAddChatMessage("{9ECFFF}[Treasure]{FFFFFF}: " .. tostring(msg), -1)

end



local function t_parse_title(title)

    if type(title) ~= "string" then return 1, tostring(title) end

    local s = title:gsub("%s+", " "):gsub("^%s+", ""):gsub("%s+$", "")

    local n, name = s:match("^(%d+)%s*[%._%-/%s]*[øØ][òÒ][%.%s]*%s*(.+)$")

    if n and name then

        return tonumber(n) or 1, (name:gsub("^%s+", ""):gsub("%s+$", ""))

    end

    n, name = s:match("^x?(%d+)%s+(.+)$")

    if n and name and tonumber(n) then

        return tonumber(n), name

    end

    return 1, s

end



local function t_remember_prize_list(items)

    state.t_prizeList = {}

    if type(items) ~= "table" then return end

    for idx, it in ipairs(items) do

        local id = it.id or it.ID or it.index or idx

        local title = it.title or it.name or ""

        local cnt, nm = t_parse_title(title)

        state.t_prizeList[tonumber(id) or id] = { name = nm, count = cnt, raw = title }

    end

end



local function t_save_logs()

    jsoncfg.save(state.treasureLogs, config.treasureLogPath)

end



local function t_load_logs()

    if not doesFileExist(config.treasureLogPath) then

        local d = getWorkingDirectory() .. "\\config"

        if not doesDirectoryExist(d) then createDirectory(d) end

        jsoncfg.save({}, config.treasureLogPath)

    end

    state.treasureLogs = jsoncfg.load(config.treasureLogPath) or {}

end



local function t_start_session()

    state.t_currentSessionItems = {}

    state.t_sessionActive = true

end



local function t_push_item(name, count)

    table.insert(state.t_currentSessionItems, { name = tostring(name or "<?>"), count = tonumber(count) or 1 })

end



local function t_finish_session()

    if #state.t_currentSessionItems == 0 then state.t_sessionActive = false; return end

    local ts = os.time()

    table.insert(state.treasureLogs, {

        timestamp = ts,

        date = os.date("%Y-%m-%d", ts),

        time = os.date("%H:%M:%S", ts),

        items = state.t_currentSessionItems

    })

    t_save_logs()

    state.t_sessionActive = false

end



local T_SELECTION_WAIT = 3.0



local function t_flush_selection(reason)

    if not state.t_pendingSelect then return end

    local id = state.t_pendingSelect.id

    local info = state.t_prizeList and state.t_prizeList[id] or nil

    local name = state.t_lastFullName or (info and info.name) or ("id="..tostring(id))

    local count = (info and info.count) or 1

    t_push_item(name, count)

    t_chat(("Âû çàáðàëè ïðåäìåò : %s %s"):format(name, count))

    state.t_pendingSelect = nil

    state.t_lastFullName = nil

end





local function t_handle_set_active_view(payload)

    local viewName = nil

    if type(payload) == "table" then viewName = payload[1]

    elseif type(payload) == "string" then viewName = payload end



    if viewName == "MountainTestDrive" then

        state.t_rewardMenuOpen = true

        state.t_waitingReopen = false

        state.t_lastActionTime = os.clock()

        -- íà÷èíàåì ñåññèþ òîëüêî åñëè óæå áûë success

        if (not state.t_sessionActive) and state.t_digSucceeded then

            t_start_session()

        end

    else

        if state.t_rewardMenuOpen then

            -- îêíî çàêðûëîñü ñåé÷àñ, íî âîçìîæíî îòêðîåòñÿ çàíîâî äëÿ âûáîðà ñëåäóþùåãî ïðåäìåòà

            state.t_rewardMenuOpen = false

            state.t_waitingReopen = true

            state.t_closeTime = os.clock()

            state.t_lastActionTime = state.t_closeTime

            -- íè÷åãî íå çàâåðøàåì íåìåäëåííî  æä¸ì grace â main()

        end

    end

end



function checkLicense()

    local serial_number = ffi.new("DWORD[1]");

    if ffi.C.GetVolumeInformationA(nil, nil, 0, serial_number, nil, nil, nil, 0) == 0 then

        state.license.status = "FAIL"; state.license.key = "HWID-ERROR"; return

    end

    state.license.key = string.format("%08x", serial_number[0])

    local secret_key = "SuperSecretKeyForMapKladScript123"

    local salt = tostring(math.random(100000, 999999))

    local signature = xor_cipher(secret_key, state.license.key .. salt)

    local request_data = { key = state.license.key, salt = salt, signature = signature, samp_nick = getSampNicknameSafe() }

    local json_body = dkjson.encode(request_data)

    local encrypted_body = base64_encode(xor_cipher(secret_key, json_body))

    asyncHttpRequest('POST', config.licUrl, { headers = { ["Content-Type"] = "application/x-www-form-urlencoded" }, data = "data=" .. encrypted_body, timeout = 15 },

    function(response)

        if response.status_code == 200 then

            local d_ok, decoded_json = pcall(dkjson.decode, response.text)

            if not d_ok or not decoded_json.response then state.license.status = "FAIL"; return end

            local decrypted_response = xor_cipher(secret_key, base64_decode(decoded_json.response))

            local s_ok, server_data = pcall(dkjson.decode, decrypted_response)

            if not s_ok or not server_data.status then state.license.status = "FAIL"; return end

            state.license.status = server_data.status

            state.license.owner = server_data.nickname or "N/A"

            state.license.expires = tonumber(server_data.expires) or 0

            if server_data.status == 'OK' then sampAddChatMessage("{00FF00}[MapKlad]: {FFFFFF}Äîáðî ïîæàëîâàòü, " .. state.license.owner .. "!", -1)

            elseif server_data.status == 'EXPIRED' then sampAddChatMessage("{FF4500}[MapKlad]: {FFFFFF}Ñðîê äåéñòâèÿ âàøåé ïîäïèñêè èñòåê.", -1)

            else sampAddChatMessage("{FF4500}[MapKlad]: {FFFFFF}Ëèöåíçèÿ íå íàéäåíà.", -1) end

        else state.license.status = "FAIL" end

    end, function(err) state.license.status = "FAIL" end)

end



function checkVersionAsync()

    asyncHttpRequest('GET', config.versionCheckUrl, { timeout = 10 }, function(r)

        if r.status_code == 200 then

            local p, d = pcall(dkjson.decode, r.text)

            if p and d and d.version and d.version ~= thisScript().version then state.updateRequired = true; state.latestVersion = d.version end

        end

    end)

end



-- Î÷èñòêà "Ë¸ãêèõ" ìàðêåðîâ

function clearLightweightMarkers()

    for i, marker in pairs(state.lightweightMarkers) do

        if marker then removeUser3dMarker(marker) end

    end

    state.lightweightMarkers = {}

end



local function isBlacklisted(point)

    for _, bl_point in ipairs(state.blacklist) do

        if bl_point.X == point.X and bl_point.Y == point.Y and bl_point.Z == point.Z then return true end

    end

    return false

end



function clearAllVisuals()

    for i, blip in pairs(state.pool) do if blip then removeBlip(blip) end end

    clearLightweightMarkers()

    state.finded, state.pool = {}, {}

end



function reloadPointsState() state.finded = {}; clearAllVisuals() end



function downloadAndSavePoints()

    state.statusMessage = "Àâòîðèçàöèÿ è çàãðóçêà òî÷åê..."

    if not state.license.key or state.license.key == "N/A" or state.license.key == "HWID-ERROR" then

        state.statusMessage = "Îøèáêà: íå óäàëîñü ïîëó÷èòü HWID."

        sampAddChatMessage("{FF4500}[MapKlad]: {FFFFFF}Íå óäàëîñü îáíîâèòü òî÷êè: íå îïðåäåëåí HWID.", -1)

        return

    end



    local secret_key = "SuperSecretKeyForMapKladScript123"

    local salt = tostring(math.random(100000, 999999))

    local signature = xor_cipher(secret_key, state.license.key .. salt)

    local request_data = { key = state.license.key, salt = salt, signature = signature, samp_nick = getSampNicknameSafe() }

    local json_body = dkjson.encode(request_data)

    local encrypted_body = base64_encode(xor_cipher(secret_key, json_body))



    local request_args = {

        timeout = 15,

        headers = { ["Content-Type"] = "application/x-www-form-urlencoded" },

        data = "data=" .. encrypted_body

    }



    asyncHttpRequest('POST', config.apiUrl, request_args,

    function(response)

        if response.status_code == 200 then

            local standard_json_text = response.text:gsub('(":%s*%-?%d+),(%d+)', '%1.%2')

            local p_ok, d = pcall(dkjson.decode, standard_json_text)

            if p_ok and d and d.coords then

                local s = jsoncfg.load(config.dataPath) or { settings = {}, data = {} }; s.data.coords = d.coords

                jsoncfg.save(s, config.dataPath); state.points = s.data.coords; state.pointsCount = #state.points

                state.statusMessage = string.format("Òî÷êè óñïåøíî îáíîâëåíû (%d øò.)", state.pointsCount); state.lastUpdateTime = os.date("%H:%M:%S"); reloadPointsState()

            else

                state.statusMessage = "Îøèáêà: íåâåðíûé ôîðìàò äàííûõ îò ñåðâåðà."

                sampAddChatMessage("{FF4500}[MapKlad]: {FFFFFF}Íå óäàëîñü ðàñïîçíàòü äàííûå îò ñåðâåðà, õîòÿ ëèöåíçèÿ âåðíà.", -1)

            end

        elseif response.status_code == 403 then

            state.statusMessage = "Îøèáêà: Äîñòóï çàïðåùåí (ëèöåíçèÿ íåäåéñòâèòåëüíà)."

            sampAddChatMessage("{FF4500}[MapKlad]: {FFFFFF}Íå óäàëîñü îáíîâèòü òî÷êè: âàøà ëèöåíçèÿ íå íàéäåíà èëè èñòåêëà.", -1)

        else

            state.statusMessage = string.format("Îøèáêà ñåðâåðà: %d.", response.status_code)

        end

    end, function(err)

        state.statusMessage = "Îøèáêà: íå óäàëîñü ïîäêëþ÷èòüñÿ."

    end)

end



function uploadNewPoint(newPointCoords, refineTargetCoords)

    local payload = { point = newPointCoords }

    if refineTargetCoords then payload.refine_target = refineTargetCoords end

    local json_body = dkjson.encode(payload)

    asyncHttpRequest('POST', config.uploadUrl, {

        headers = { ["Content-Type"] = "application/json; charset=utf-8" },

        data    = json_body,

        timeout = 15

    },

    function(response)

        if response.status_code == 200 then

            local ok, res_data = pcall(dkjson.decode, response.text)

            if ok and type(res_data) == 'table' then

                if res_data.status == 'success' then

                    -- success òèõî

                else

                    local err_msg = res_data.message or "íåèçâåñòíàÿ îøèáêà"

                    sampAddChatMessage(string.format("{FF4500}[MapKlad]: {FFFFFF}Îøèáêà îò ñåðâåðà: %s", err_msg),-1)

                end

            else

                sampAddChatMessage("{FF4500}[MapKlad]: {FFFFFF}Êðèòè÷åñêàÿ îøèáêà: íåâåðíûé ôîðìàò îòâåòà.", -1)

            end

        else

            sampAddChatMessage(string.format("{FF4500}[MapKlad]: {FFFFFF}Îøèáêà îòïðàâêè äàííûõ (êîä: %d).", response.status_code),-1)

        end

    end,

    function(err)

        sampAddChatMessage(string.format("{FF4500}[MapKlad]: {FFFFFF}Îøèáêà ñåòè ïðè îòïðàâêå òî÷êè: %s", tostring(err)),-1)

    end)

end



-- ÎÒÏÐÀÂÊÀ ÓÑÏÅØÍÎÃÎ ÊËÀÄÀ ÍÀ ÑÅÐÂÅÐ (ñ íèêîì, ÷òîáû â admin.php ïîêàçûâàëñÿ èãðîê)

function reportSuccessfulDig(point)

    if not state.license or not state.license.key or state.license.key == "N/A" or state.license.key == "HWID-ERROR" then return end

    if not point then return end



    -- Ëîêàëüíàÿ àíòè-äåäóïëèêàöèÿ (10 ìèíóò) ïî HWID+êîîðä+äàòà

    state._recentReports = state._recentReports or {}

    local function q(v) return math.floor((v + 0.05) * 10) / 10 end

    local cell = string.format("%s|%.1f|%.1f|%.1f|%s", state.license.key, q(point.X), q(point.Y), q(point.Z), os.date("%Y-%m-%d"))

    if state._recentReports[cell] and os.clock() - state._recentReports[cell] < 600 then

        return

    end

    state._recentReports[cell] = os.clock()



    local secret_key = "SuperSecretKeyForMapKladScript123"

    local salt = tostring(math.random(100000, 999999))

    local signature = xor_cipher(secret_key, state.license.key .. salt)



    local payload = {

        key = state.license.key,

        salt = salt,

        signature = signature,

        point = { X = point.X, Y = point.Y, Z = point.Z },

        event_ts = os.time(),

        samp_nick = getSampNicknameSafe() -- <- ÂÀÆÍÎ: Íèê èãðîêà óõîäèò íà ñåðâåð

    }



    local json_body = dkjson.encode(payload)

    local encrypted_body = base64_encode(xor_cipher(secret_key, json_body))



    asyncHttpRequest('POST', config.kladUrl, {

        headers = { ["Content-Type"] = "application/x-www-form-urlencoded" },

        data = "data=" .. encrypted_body,

        timeout = 15

    },

    function(response) end,

    function(err) end)

end



function cmd_addTestPoint()

    if not settings.enabled[0] or state.license.status ~= "OK" then

        sampAddChatMessage("{FF4500}[MapKlad]: {FFFFFF}Ñêðèïò âûêëþ÷åí èëè ëèöåíçèÿ íåàêòèâíà.", -1)

        return

    end



    local pX, pY, pZ = getCharCoordinates(PLAYER_PED)

    sampAddChatMessage(string.format("{00FF00}[MapKlad]: {FFFFFF}ÒÅÑÒ: Îòïðàâêà êîîðäèíàò (X:%.2f, Y:%.2f, Z:%.2f) íà ñåðâåð...", pX, pY, pZ), -1)

    uploadNewPoint({ X = pX, Y = pY, Z = pZ }, nil)

end



local function countFoundPoints() local c = 0; for _ in pairs(state.finded) do c = c + 1 end; return c end

local function isPointInsideZone(x, y) if not state.zoneActive or not state.currentZoneCoords.left then return false end; return x >= state.currentZoneCoords.left and x <= state.currentZoneCoords.right and y >= state.currentZoneCoords.up and y <= state.currentZoneCoords.down end

local function calculatePointsInZone() if not state.zoneActive then state.pointsInZoneCount = 0; return end; local c = 0; for _, p in ipairs(state.points) do if isPointInsideZone(p.X, p.Y) and not isBlacklisted(p) then c = c + 1 end end; state.pointsInZoneCount = c end



function saveScriptData()

    local dataToSave = {

        settings = {

            enabled = settings.enabled[0],

            markers3D = settings.markers3D[0],

            zoneOnly = settings.zoneOnly[0],

            removeFlickerZone = settings.removeFlickerZone[0],

            drawDistance = settings.drawDistance[0],

            checkDistance = settings.checkDistance[0],

            blipIcon = settings.blipIcon[0],

            markerRadius = settings.markerRadius[0],

            markerDrawDistance = settings.markerDrawDistance[0],

            markerType = settings.markerType[0],

            markerColorNormal = {settings.markerColorNormal[0], settings.markerColorNormal[1], settings.markerColorNormal[2], settings.markerColorNormal[3]},

            markerColorChecked = {settings.markerColorChecked[0], settings.markerColorChecked[1], settings.markerColorChecked[2], settings.markerColorChecked[3]}

        },

        data = { coords = state.points }

    };

    jsoncfg.save(dataToSave, config.dataPath)

    jsoncfg.save(state.blacklist, config.blacklistPath)

end



function loadScriptData()

    local defaultSettings = {

        enabled = true, markers3D = true, zoneOnly = false, removeFlickerZone = true,

        drawDistance = 650, checkDistance = 10, blipIcon = 56, markerRadius = 1.5,

        markerDrawDistance = 100, markerType = 0,

        markerColorNormal = {1,1,1,1}, markerColorChecked = {1,0.2,0.2,1}

    };

    if not doesFileExist(config.dataPath) then local d = getWorkingDirectory() .. "\\config"; if not doesDirectoryExist(d) then createDirectory(d) end; jsoncfg.save({settings=defaultSettings, data={coords={}}}, config.dataPath) end

    local lD = jsoncfg.load(config.dataPath)

    if not lD or not lD.settings or not lD.data then sampAddChatMessage("{FFFF00}[MapKlad]: {FFFFFF}Ôàéë äàííûõ ïîâðåæäåí, ñîçäàþ íîâûé.", -1); jsoncfg.save({settings=defaultSettings, data={coords={}}}, config.dataPath); lD = {settings=defaultSettings, data={coords={}}} end

    for k, v in pairs(defaultSettings) do if lD.settings[k] == nil then lD.settings[k] = v end end

    

    settings.enabled[0] = lD.settings.enabled; settings.markers3D[0] = lD.settings.markers3D; settings.zoneOnly[0] = lD.settings.zoneOnly; settings.removeFlickerZone[0] = lD.settings.removeFlickerZone

    settings.drawDistance[0] = lD.settings.drawDistance; settings.checkDistance[0] = lD.settings.checkDistance; settings.blipIcon[0] = lD.settings.blipIcon

    settings.markerRadius[0] = lD.settings.markerRadius

    settings.markerDrawDistance[0] = lD.settings.markerDrawDistance

    settings.markerType[0] = lD.settings.markerType

    for i=0,3 do settings.markerColorNormal[i] = lD.settings.markerColorNormal[i+1] end

    for i=0,3 do settings.markerColorChecked[i] = lD.settings.markerColorChecked[i+1] end

    

    state.points = lD.data.coords or {}; state.pointsCount = #state.points; state.statusMessage = string.format("Çàãðóæåíî: %d òî÷åê", state.pointsCount)

    if not doesFileExist(config.blacklistPath) then jsoncfg.save({}, config.blacklistPath) end; state.blacklist = jsoncfg.load(config.blacklistPath) or {}

end



--[[---------------------------------------------------------------------------------------

                                        ÔÓÍÊÖÈÈ ÐÈÑÎÂÀÍÈß

-----------------------------------------------------------------------------------------]]

function drawCircleIn3d(x, y, z, radius, polygons, width, color)

    local step = math.floor(360 / (polygons or 36)); local sX_old, sY_old

    for angle = 0, 360, step do

        local lX = radius * math.cos(math.rad(angle)) + x; local lY = radius * math.sin(math.rad(angle)) + y; local lZ = z

        local _, sX, sY, sZ, _, _ = convert3DCoordsToScreenEx(lX, lY, lZ)

        if sZ > 1 then if sX_old and sY_old then renderDrawLine(sX, sY, sX_old, sY_old, width, color) end; sX_old, sY_old = sX, sY end

    end

end



--[[---------------------------------------------------------------------------------------

                                        UI È ÈÍÒÅÐÔÅÉÑ

-----------------------------------------------------------------------------------------]]

-- ÂÎÇÂÐÀÙÅÍÀ ÑÒÀÐÀß ÒÅÌÀ (ÁÅÇ ImGuiCol_TableHeaderBg è ò.ä.)

function imgui.DarkTheme() 

    imgui.SwitchContext(); 

    local style=imgui.GetStyle(); 

    style.WindowPadding=imgui.ImVec2(8,8); 

    style.FramePadding=imgui.ImVec2(5,4); 

    style.ItemSpacing=imgui.ImVec2(6,4); 

    style.ItemInnerSpacing=imgui.ImVec2(4,4); 

    style.ScrollbarSize=12; 

    style.GrabMinSize=10; 

    style.WindowBorderSize=1; 

    style.ChildBorderSize=1; 

    style.PopupBorderSize=1; 

    style.FrameBorderSize=0; 

    style.WindowRounding=6; 

    style.ChildRounding=6; 

    style.FrameRounding=4; 

    style.PopupRounding=6; 

    style.ScrollbarRounding=9; 

    style.GrabRounding=4; 

    style.TabRounding=4; 

    style.WindowTitleAlign=imgui.ImVec2(0.5,0.5); 

    style.ButtonTextAlign=imgui.ImVec2(0.5,0.5); 

    local colors=style.Colors; 

    local accentColor=imgui.ImVec4(0.2,0.45,0.85,1); 

    local hoverColor=imgui.ImVec4(0.25,0.55,0.95,1); 

    local bgColor=imgui.ImVec4(0.11,0.11,0.13,1); 

    local frameBgColor=imgui.ImVec4(0.16,0.16,0.18,1); 

    local titleBgColor=imgui.ImVec4(0.08,0.08,0.09,1); 

    colors[imgui.Col.Text]=imgui.ImVec4(0.95,0.96,0.98,1); 

    colors[imgui.Col.TextDisabled]=imgui.ImVec4(0.36,0.42,0.47,1); 

    colors[imgui.Col.WindowBg]=bgColor; 

    colors[imgui.Col.ChildBg]=bgColor; 

    colors[imgui.Col.PopupBg]=imgui.ImVec4(0.08,0.08,0.09,0.94); 

    colors[imgui.Col.Border]=imgui.ImVec4(0.3,0.3,0.33,0.5); 

    colors[imgui.Col.BorderShadow]=imgui.ImVec4(0,0,0,0); 

    colors[imgui.Col.FrameBg]=frameBgColor; 

    colors[imgui.Col.FrameBgHovered]=imgui.ImVec4(0.22,0.22,0.25,1); 

    colors[imgui.Col.FrameBgActive]=imgui.ImVec4(0.25,0.25,0.28,1); 

    colors[imgui.Col.TitleBg]=titleBgColor; 

    colors[imgui.Col.TitleBgActive]=accentColor; 

    colors[imgui.Col.TitleBgCollapsed]=imgui.ImVec4(0.08,0.08,0.09,0.7); 

    colors[imgui.Col.MenuBarBg]=imgui.ImVec4(0.14,0.14,0.16,1); 

    colors[imgui.Col.ScrollbarBg]=imgui.ImVec4(0.02,0.02,0.02,0.53); 

    colors[imgui.Col.ScrollbarGrab]=imgui.ImVec4(0.31,0.31,0.31,1); 

    colors[imgui.Col.ScrollbarGrabHovered]=imgui.ImVec4(0.41,0.41,0.41,1); 

    colors[imgui.Col.ScrollbarGrabActive]=imgui.ImVec4(0.51,0.51,0.51,1); 

    colors[imgui.Col.CheckMark]=accentColor; 

    colors[imgui.Col.SliderGrab]=accentColor; 

    colors[imgui.Col.SliderGrabActive]=hoverColor; 

    colors[imgui.Col.Button]=accentColor; 

    colors[imgui.Col.ButtonHovered]=hoverColor; 

    colors[imgui.Col.ButtonActive]=imgui.ImVec4(0.15,0.4,0.8,1); 

    colors[imgui.Col.Header]=accentColor; 

    colors[imgui.Col.HeaderHovered]=hoverColor; 

    colors[imgui.Col.HeaderActive]=imgui.ImVec4(0.15,0.4,0.8,1); 

    colors[imgui.Col.Separator]=colors[imgui.Col.Border]; 

    colors[imgui.Col.SeparatorHovered]=imgui.ImVec4(0.2,0.45,0.85,0.78); 

    colors[imgui.Col.SeparatorActive]=accentColor; 

    colors[imgui.Col.ResizeGrip]=imgui.ImVec4(0.2,0.45,0.85,0.25); 

    colors[imgui.Col.ResizeGripHovered]=imgui.ImVec4(0.25,0.55,0.95,0.67); 

    colors[imgui.Col.ResizeGripActive]=accentColor; 

    colors[imgui.Col.Tab]=imgui.ImVec4(0.18,0.35,0.6,0.86); 

    colors[imgui.Col.TabHovered]=hoverColor; 

    colors[imgui.Col.TabActive]=accentColor; 

    colors[imgui.Col.TabUnfocused]=imgui.ImVec4(0.07,0.1,0.15,0.97); 

    colors[imgui.Col.TabUnfocusedActive]=imgui.ImVec4(0.14,0.26,0.42,1); 

    colors[imgui.Col.PlotLines]=imgui.ImVec4(0.61,0.61,0.61,1); 

    colors[imgui.Col.PlotLinesHovered]=imgui.ImVec4(1,0.43,0.35,1); 

    colors[imgui.Col.PlotHistogram]=imgui.ImVec4(0.9,0.7,0,1); 

    colors[imgui.Col.PlotHistogramHovered]=imgui.ImVec4(1,0.6,0,1); 

    colors[imgui.Col.TextSelectedBg]=imgui.ImVec4(0.2,0.45,0.85,0.35); 

    colors[imgui.Col.DragDropTarget]=imgui.ImVec4(1,1,0,0.9); 

    colors[imgui.Col.NavHighlight]=accentColor; 

    colors[imgui.Col.NavWindowingHighlight]=imgui.ImVec4(1,1,1,0.7); 

    colors[imgui.Col.NavWindowingDimBg]=imgui.ImVec4(0.8,0.8,0.8,0.2); 

    colors[imgui.Col.ModalWindowDimBg]=imgui.ImVec4(0.08,0.08,0.09,0.6); 

end



function imgui.TextQuestion(text) imgui.TextDisabled(u8"(?)"); if imgui.IsItemHovered() then imgui.BeginTooltip(); imgui.PushTextWrapPos(450); imgui.TextUnformatted(text); imgui.PopTextWrapPos(); imgui.EndTooltip() end end



imgui.OnFrame(function()

    if state.updateRequired then return true end

    if state.mainWindowState[0] or state.license.status == "FAIL" or state.license.status == "EXPIRED" then return true end

    return false

end,

function()

    imgui.DarkTheme()

    if state.updateRequired then

        local sw, sh = getScreenResolution(); local size = imgui.ImVec2(500, 200)

        imgui.SetNextWindowSize(size); imgui.SetNextWindowPos(imgui.ImVec2(sw/2 - size.x/2, sh/2 - size.y/2))

        imgui.Begin("##Update", false, imgui.WindowFlags.NoCollapse + imgui.WindowFlags.NoResize + imgui.WindowFlags.NoMove + imgui.WindowFlags.NoTitleBar)

        imgui.SetCursorPosY(20); local title = u8"Äîñòóïíî îáíîâëåíèå!"; imgui.SetCursorPosX(size.x/2 - imgui.CalcTextSize(title).x/2); imgui.TextColored(imgui.ImVec4(1, 0.84, 0, 1), title)

        imgui.Separator(); imgui.SetCursorPosY(imgui.GetCursorPosY() + 15); imgui.TextWrapped(u8(string.format("Âàøà âåðñèÿ ñêðèïòà (%s) óñòàðåëà. Ïîæàëóéñòà, îáíîâèòåñü äî àêòóàëüíîé âåðñèè (%s).", thisScript().version, state.latestVersion)))

        imgui.SetCursorPosY(imgui.GetCursorPosY() + 15); imgui.TextWrapped(u8"Äëÿ ýòîãî ïåðåéäèòå â Discord-êàíàë ïðîåêòà è ñêà÷àéòå íîâóþ âåðñèþ â ðàçäåëå #update.")

        imgui.End()

        return

    end

    if state.license.status == "FAIL" then

        local sw, sh = getScreenResolution(); local size = imgui.ImVec2(500, 220)

        imgui.SetNextWindowSize(size); imgui.SetNextWindowPos(imgui.ImVec2(sw/2 - size.x/2, sh/2 - size.y/2))

        imgui.Begin("##Subscription", false, imgui.WindowFlags.NoCollapse + imgui.WindowFlags.NoResize + imgui.WindowFlags.NoMove + imgui.WindowFlags.NoTitleBar)

        imgui.SetCursorPosY(20); local title_text = u8("Ëèöåíçèÿ íå àêòèâèðîâàíà"); imgui.SetCursorPosX(size.x/2 - imgui.CalcTextSize(title_text).x/2); imgui.TextColored(imgui.ImVec4(1, 0.2, 0.2, 1), title_text)

        imgui.Separator(); imgui.SetCursorPosY(imgui.GetCursorPosY() + 15); imgui.TextWrapped(u8("Äëÿ àêòèâàöèè ñêðèïòà, ïîæàëóéñòà, ñêîïèðóéòå âàø êëþ÷ (HWID), íàæàâ íà êíîïêó íèæå, è îòïðàâüòå åãî ðàçðàáîò÷èêó."))

        imgui.PushStyleColor(imgui.Col.Button,imgui.ImVec4(0.2,0.2,0.2,1.0));imgui.PushStyleColor(imgui.Col.ButtonHovered,imgui.ImVec4(0.3,0.3,0.3,1.0));imgui.PushStyleColor(imgui.Col.ButtonActive,imgui.ImVec4(0.35,0.35,0.35,1.0))

        imgui.SetCursorPosY(imgui.GetCursorPosY() + 20); imgui.Text(u8"Âàø êëþ÷ (HWID):")

        if imgui.Button(u8(state.license.key), imgui.ImVec2(-1, 30)) then setClipboardText(state.license.key); sampAddChatMessage("{FFFF00}[MapKlad]: {FFFFFF}Êëþ÷ ñêîïèðîâàí â áóôåð îáìåíà.", -1) end

        imgui.PopStyleColor(3); imgui.End()

        return

    end

    if state.license.status == "EXPIRED" then

        local sw, sh = getScreenResolution(); local size = imgui.ImVec2(500, 220)

        imgui.SetNextWindowSize(size); imgui.SetNextWindowPos(imgui.ImVec2(sw/2 - size.x/2, sh/2 - size.y/2))

        imgui.Begin("##Subscription", false, imgui.WindowFlags.NoCollapse + imgui.WindowFlags.NoResize + imgui.WindowFlags.NoMove + imgui.WindowFlags.NoTitleBar)

        imgui.SetCursorPosY(20); local title_text = u8("Ïîäïèñêà èñòåêëà"); imgui.SetCursorPosX(size.x/2 - imgui.CalcTextSize(title_text).x/2); imgui.TextColored(imgui.ImVec4(1, 0.2, 0.2, 1), title_text)

        imgui.Separator(); imgui.SetCursorPosY(imgui.GetCursorPosY() + 15); imgui.TextWrapped(u8("Ñðîê äåéñòâèÿ âàøåé ïîäïèñêè çàêîí÷èëñÿ."))

        imgui.TextWrapped(u8("Äëÿ ïðîäëåíèÿ, ïîæàëóéñòà, ñâÿæèòåñü ñ ðàçðàáîò÷èêîì."))

        imgui.PushStyleColor(imgui.Col.Button,imgui.ImVec4(0.2,0.2,0.2,1.0));imgui.PushStyleColor(imgui.Col.ButtonHovered,imgui.ImVec4(0.3,0.3,0.3,1.0));imgui.PushStyleColor(imgui.Col.ButtonActive,imgui.ImVec4(0.35,0.35,0.35,1.0))

        imgui.SetCursorPosY(imgui.GetCursorPosY() + 20); imgui.Text(u8"Âàø êëþ÷ (HWID):")

        if imgui.Button(u8(state.license.key), imgui.ImVec2(-1, 30)) then setClipboardText(state.license.key); sampAddChatMessage("{FFFF00}[MapKlad]: {FFFFFF}Êëþ÷ ñêîïèðîâàí â áóôåð îáìåíà.", -1) end

        imgui.PopStyleColor(3); imgui.End()

        return

    end



    local sw, sh = getScreenResolution();

    imgui.SetNextWindowSize(imgui.ImVec2(760, 520), imgui.Cond.Appearing)

    imgui.SetNextWindowSizeConstraints(imgui.ImVec2(720, 480), imgui.ImVec2(2000, 2000))

    imgui.SetNextWindowPos(imgui.ImVec2(sw/2,sh/2), imgui.Cond.FirstUseEver, imgui.ImVec2(0.5,0.5))

    imgui.Begin(u8(thisScript().name .. " " .. thisScript().version), state.mainWindowState, imgui.WindowFlags.NoResize)



    if imgui.Button(u8"Íàñòðîéêè", imgui.ImVec2(160, 25)) then state.activeTab = 1 end

    imgui.SameLine(0, 5)

    if imgui.Button(u8"3D Ìàðêåðû", imgui.ImVec2(160, 25)) then state.activeTab = 2 end

    imgui.SameLine(0, 5)

    if imgui.Button(u8"Òî÷êè", imgui.ImVec2(160, 25)) then state.activeTab = 3 end

    imgui.SameLine(0, 5)

    if imgui.Button(u8"Ëîãè êëàäîâ", imgui.ImVec2(160, 25)) then state.activeTab = 4 end

    imgui.Separator()



    if state.activeTab == 1 then

        imgui.Checkbox(u8"Âêëþ÷èòü ñêðèïò", settings.enabled); imgui.SameLine(); imgui.TextQuestion(u8"Âêëþ÷àåò/âûêëþ÷àåò ôóíêöèîíàë ñêðèïòà.")

        if imgui.Checkbox(u8"Òîëüêî â ïðåäåëàõ çîíû", settings.zoneOnly) then reloadPointsState() end; imgui.SameLine(); imgui.TextQuestion(u8"Îòîáðàæàòü òî÷êè òîëüêî â çîíå êàðòû êëàäîâ.")

        imgui.Checkbox(u8"Óáðàòü ìèãàþùóþ çîíó", settings.removeFlickerZone); imgui.SameLine(); imgui.TextQuestion(u8"Ñêðûâàåò âèçóàëüíîå îòîáðàæåíèå ìèíóòíîé çîíû îò êàðòû êëàäîâ.")

        imgui.Separator()

        imgui.Text(u8"Ðàäèóñ îòîáðàæåíèÿ òî÷åê"); imgui.PushItemWidth(-3); imgui.SliderInt("##draw_dist", settings.drawDistance, 0, 1500); imgui.PopItemWidth()

        imgui.Text(u8"Ðàäèóñ ïðîâåðêè òî÷åê"); imgui.PushItemWidth(-1); imgui.SliderInt("##check_dist", settings.checkDistance, 0, 50); imgui.PopItemWidth()

        imgui.Text(u8"Èêîíêà íà êàðòå (1-63)"); imgui.PushItemWidth(-1); imgui.SliderInt("##blip_icon", settings.blipIcon, 1, 63); imgui.PopItemWidth()

        imgui.Separator(); if imgui.Button(u8"Ñêà÷àòü/Îáíîâèòü òî÷êè", imgui.ImVec2(-1, 30)) then downloadAndSavePoints() end

        imgui.Text(u8("Ñòàòóñ: "..tostring(state.statusMessage))); imgui.Text(u8("Îáíîâëåíî: "..tostring(state.lastUpdateTime)))

        imgui.Separator(); imgui.Text(u8"Ïîäïèñêà:"); imgui.SameLine()

        if state.license.expires == 0 then imgui.TextColored(imgui.ImVec4(0, 1, 0.5, 1), u8("Íàâñåãäà (Âëàäåëåö: "..state.license.owner..")"))

        else imgui.TextColored(imgui.ImVec4(0, 1, 0.5, 1), u8("Àêòèâíà äî: "..os.date("%d.%m.%Y %H:%M", state.license.expires).." (Âëàäåëåö: "..state.license.owner..")")) end

    

    elseif state.activeTab == 2 then

        -- 3D ÌÀÐÊÅÐÛ

        imgui.Checkbox(u8"Âêëþ÷èòü 3D ìàðêåðû", settings.markers3D); 

        imgui.SameLine(); imgui.TextQuestion(u8"Îòîáðàæàòü 3D ìàðêåðû íàä òî÷êàìè êëàäîâ.")



        if settings.markers3D[0] then

            imgui.Separator()

            imgui.Text(u8"Òèï ìàðêåðîâ:")

            

            -- FIX: Combo íå êðàøèò, ìàññèâ const char* âìåñòî ñòðîêè

            local oldMarkerType = settings.markerType[0]

            local markerTypeItems = { u8'Ëåãêèå (ñòàíäàðòíûå)', u8'Êðàñèâûå (êðóãè)' }

            local itemsArr = new['const char*'][#markerTypeItems]()

            for i=1,#markerTypeItems do itemsArr[i-1] = markerTypeItems[i] end



            imgui.PushItemWidth(250)

            if imgui.Combo(u8"##markerTypeCombo", settings.markerType, itemsArr, #markerTypeItems) then

                if oldMarkerType == 0 and settings.markerType[0] == 1 then

                    clearLightweightMarkers()

                elseif oldMarkerType == 1 and settings.markerType[0] == 0 then

                    -- ïåðåõîä îáðàòíî íà ëåãêèå

                end

            end

            imgui.PopItemWidth()

            

            imgui.SameLine()

            imgui.TextQuestion(u8"Ëåãêèå  ñòàíäàðòíûå ìàðêåðû SA-MP (òðåóãîëüíèêè), ïî÷òè íå âëèÿþò íà FPS.\nÊðàñèâûå  ðèñóåìûå 3D-êðóãè, ìîãóò ñíèæàòü FPS.")

            

            imgui.Separator()

            imgui.Text(u8"Îáùèå íàñòðîéêè ìàðêåðîâ:")

            imgui.PushItemWidth(-200)

            imgui.SliderInt(u8"Äèñòàíöèÿ îòðèñîâêè (ì)", settings.markerDrawDistance, 30, 300)

            imgui.PopItemWidth()

            

            if settings.markerType[0] == 1 then

                imgui.Separator()

                imgui.Text(u8"Íàñòðîéêè 'Êðàñèâûõ' ìàðêåðîâ:")

                imgui.PushItemWidth(-200)

                imgui.SliderFloat(u8"Ðàäèóñ ìàðêåðà", settings.markerRadius, 0.5, 5.0, "%.1f")

                imgui.PopItemWidth()

                imgui.Text(u8"Öâåò îáû÷íîé òî÷êè:")

                imgui.ColorEdit4(u8"##markercolor_normal", settings.markerColorNormal)

                imgui.Text(u8"Öâåò ïðîâåðåííîé òî÷êè:")

                imgui.ColorEdit4(u8"##markercolor_checked", settings.markerColorChecked)

            end

        end





    elseif state.activeTab == 4 then

        local dates_map = {}

        for idx, entry in ipairs(state.treasureLogs) do

            local d = entry.date or "????-??-??"

            if not dates_map[d] then dates_map[d] = { count = 0, idxs = {} } end

            dates_map[d].count = dates_map[d].count + 1

            table.insert(dates_map[d].idxs, idx)

        end

        local dates = {}

        for d,_ in pairs(dates_map) do table.insert(dates, d) end

        table.sort(dates, function(a,b) return a>b end)



        imgui.BeginChild("DatesList", imgui.ImVec2(180, 0), true)

        for i, d in ipairs(dates) do

            local label = string.format("%s  (%d)", d, dates_map[d].count)

            local selected = (state.selectedLogDateIndex == i)

            if imgui.Selectable(u8(label), selected) then

                state.selectedLogDateIndex = i

                state.selectedLogSessionIndex = -1

            end

            if selected then imgui.SetItemDefaultFocus() end

        end

        imgui.EndChild()



        imgui.SameLine()

        imgui.BeginGroup()

        imgui.Text(u8"Ñåññèè:")

        imgui.Separator()



        if state.selectedLogDateIndex ~= -1 and dates[state.selectedLogDateIndex] then

            local d = dates[state.selectedLogDateIndex]

            local idxs = dates_map[d].idxs

            table.sort(idxs, function(a,b)

                local ea = state.treasureLogs[a]; local eb = state.treasureLogs[b]

                return (ea.timestamp or 0) > (eb.timestamp or 0)

            end)



            imgui.BeginChild("Sessions", imgui.ImVec2(390, 330), true)

            -- Íóìåðàöèÿ "Êëàä ¹N" ïî ïîðÿäêó íàõîäîê çà äåíü

            local num_map = {}

            do

                local tmp = {}

                for _, gi2 in ipairs(idxs) do table.insert(tmp, gi2) end

                table.sort(tmp, function(a,b)

                    local ea = state.treasureLogs[a]; local eb = state.treasureLogs[b]

                    return (ea.timestamp or 0) < (eb.timestamp or 0)

                end)

                for i2, gi2 in ipairs(tmp) do num_map[gi2] = i2 end

            end

            for _, gi in ipairs(idxs) do

                local e = state.treasureLogs[gi]

                local num = num_map[gi] or 0

                local head = string.format("[%s] Êëàä ¹%d", e.time or "??:??:??", num)

                if imgui.CollapsingHeader(u8(head)) then

                    for _, it in ipairs(e.items) do

                        imgui.BulletText(u8(string.format("%s x%s", it.name, tostring(it.count))))

                    end

                end

            end

            imgui.EndChild()

        else

            imgui.Text(u8"Âûáåðèòå äàòó ñëåâà")

        end

        -- Èòîã ïî âûáðàííîé äàòå

        if state.selectedLogDateIndex ~= -1 and dates[state.selectedLogDateIndex] then

            local d = dates[state.selectedLogDateIndex]

            local total = dates_map[d].count or 0

            imgui.Separator()

            imgui.Text(u8"Èòîãè çà äàòó:")

            imgui.BeginChild("Summary", imgui.ImVec2(390, 70), true)

            imgui.Columns(2, "sumcols", false)

            imgui.Text(u8"Äàòà"); imgui.NextColumn(); imgui.Text(u8(d)); imgui.NextColumn()

            imgui.Text(u8"Êëàäîâ âûêîïàíî"); imgui.NextColumn(); imgui.Text(u8(tostring(total))); imgui.NextColumn()

            imgui.Columns(1)

            imgui.EndChild()

        end

    



        imgui.Separator()

        if imgui.Button(u8"Î÷èñòèòü ëîãè", imgui.ImVec2(180, 28)) then

            state.treasureLogs = {}

            t_save_logs()

            state.selectedLogDateIndex = -1

            state.selectedLogSessionIndex = -1

            sampAddChatMessage("{9ECFFF}[Treasure]{FFFFFF}: Ëîãè î÷èùåíû.", -1)

        end

        imgui.EndGroup()



    

    elseif state.activeTab == 3 then

        imgui.BeginChild("PointsList", imgui.ImVec2(180, 0), true); 

        local pX, pY, pZ = getCharCoordinates(PLAYER_PED); 

        local distance_table = {}; 

        for i, point in ipairs(state.points) do 

            table.insert(distance_table, { index = i, distance = getDistanceBetweenCoords3d(pX, pY, pZ, point.X, point.Y, point.Z) }) 

        end

        table.sort(distance_table, function(a, b) return a.distance < b.distance end); 

        for _, item in ipairs(distance_table) do 

            local is_selected = (state.selectedPointIndex == item.index); 

            if imgui.Selectable(u8("Òî÷êà ¹" .. item.index), is_selected) then state.selectedPointIndex = item.index end; 

            if is_selected then imgui.SetItemDefaultFocus() end 

        end; 

        imgui.EndChild()

        imgui.SameLine(); imgui.BeginGroup()

        if state.selectedPointIndex ~= -1 and state.points[state.selectedPointIndex] then

            local point = state.points[state.selectedPointIndex]; 

            local dist = getDistanceBetweenCoords3d(pX, pY, pZ, point.X, point.Y, point.Z)

            imgui.Text(u8("Èíôîðìàöèÿ î òî÷êå ¹" .. state.selectedPointIndex)); 

            imgui.Separator(); 

            imgui.Text(u8(string.format("Ðàññòîÿíèå: %.f ìåòðîâ", dist))); 

            imgui.Separator()

            if imgui.Button(u8"Ïîñòàâèòü ìåòêó", imgui.ImVec2(290, 30)) then 

                placeWaypoint(point.X, point.Y, point.Z); 

                sampAddChatMessage(string.format("[MapKlad]: Óñòàíîâëåíà ìåòêà íà òî÷êó ¹%d.", state.selectedPointIndex), -1) 

            end

            if imgui.Button(u8"Óäàëèòü òî÷êó", imgui.ImVec2(290, 30)) then 

                table.remove(state.points, state.selectedPointIndex); 

                state.selectedPointIndex = -1; 

                sampAddChatMessage("[MapKlad]: Òî÷êà óäàëåíà èç ñïèñêà.", -1); 

                reloadPointsState() 

            end

            if imgui.Button(u8"Äîáàâèòü â ÷åðíûé ñïèñîê", imgui.ImVec2(290, 30)) then 

                table.insert(state.blacklist, point); 

                table.remove(state.points, state.selectedPointIndex); 

                state.selectedPointIndex = -1; 

                sampAddChatMessage("[MapKlad]: Òî÷êà äîáàâëåíà â ÷åðíûé ñïèñîê.", -1); 

                reloadPointsState() 

            end

        else 

            imgui.Text(u8"Âûáåðèòå òî÷êó èç ñïèñêà ñëåâà") 

        end

        imgui.EndGroup()



    end

    imgui.End()

end)



--[[---------------------------------------------------------------------------------------

                                        SAMP EVENTS

-----------------------------------------------------------------------------------------]]

local function removeGangZone(zoneId) local bs = raknetNewBitStream(); raknetBitStreamWriteInt16(bs, zoneId); raknetEmulRpcReceiveBitStream(120, bs) end



if arizona_events_ok then

    function acef.onArizonaSend(data)

        if data.text == "excavations.clickOnTrigger" then

            local pX, pY, pZ = getCharCoordinates(PLAYER_PED)

            

            local closest_point_index = -1

            local min_distance = 5.0

            

            for i, point in ipairs(state.points) do

                if not isBlacklisted(point) then

                    local dist = getDistanceBetweenCoords3d(pX, pY, pZ, point.X, point.Y, point.Z)

                    if dist < min_distance then

                        min_distance = dist

                        closest_point_index = i

                    end

                end

            end

            

            local point_coords = { X = pX, Y = pY, Z = pZ }

            local target_coords = nil 



            if closest_point_index ~= -1 then

                local point_to_refine = state.points[closest_point_index]

                target_coords = { X = point_to_refine.X, Y = point_to_refine.Y, Z = point_to_refine.Z }

            end

            uploadNewPoint(point_coords, target_coords)

            

            if state.diggingCompleted then return end

            state.diggingCompleted = true

            

            local last_found_index

            for i,_ in pairs(state.finded) do last_found_index = i end

            if last_found_index and state.points[last_found_index] then 

                state.digLocation = state.points[last_found_index] 

            end



        elseif data.text == "excavations.successfulSpaceClick" then

            if state.digLocation then

                reportSuccessfulDig(state.digLocation)

            end

            state.t_digSucceeded = true

        

            if not state.t_sessionActive then t_start_session() end



        elseif data.text:match("^mountain%.testDrive%.selectVehicle|%d+$") then

            local id = tonumber(data.text:match("|(%d+)$"))

            if id then state.t_pendingSelect = { id = id, t = os.clock() }; state.t_lastActionTime = os.clock() end



        end

    end



    function acef.onArizonaDisplay(data)

        local decoded = acef.decode and acef.decode(data) == true

        if decoded then

            local ev = tostring(data.event or "")

            local js = data.json



            if ev == "event.setActiveView" then

                t_handle_set_active_view(js)

            elseif ev == "event.mountain.testDrive.addVehicles" then

                local items = nil

                if type(js) == "table" and type(js[1]) == "string" then

                    local ok, t = pcall(dkjson.decode, js[1]); if ok then items = t end

                elseif type(js) == "table" and type(js[1]) == "table" then

                    items = js[1]

                elseif type(js) == "string" then

                    local ok, t = pcall(dkjson.decode, js); if ok then items = t end

                end

                t_remember_prize_list(items)

            end

        end



        if state.diggingCompleted and data.text:find("event.mountain.testDrive.addVehicles") then

            state.diggingCompleted = false

            state.digLocation = nil

            if state.zoneActive then 

                state.zoneActive = false; 

                state.currentZoneCoords = {}; 

                state.pointsInZoneCount = 0; 

                sampAddChatMessage("{00FF00}[MapKlad]: {FFFFFF}Êëàä âûêîïàí, çîíà óäàëåíà.", -1) 

            end

        end

    end



else lua_thread.create(function() wait(5000); sampAddChatMessage("{FFFF00}[MapKlad]: {FFFFFF}arizona-events íå íàéäåí. Íåêîòîðûå ôóíêöèè ìîãóò íå ðàáîòàòü.", -1) end)

end



function sampev.onCreateGangZone(zoneId, squareStart, squareEnd, color)

    if color == -16776961 and zoneId == 1023 then

        state.zoneActive = true; state.currentZoneCoords = {left = squareStart.x, up = squareStart.y, right = squareEnd.x, down = squareEnd.y}

        sampAddChatMessage("{00FF00}[MapKlad]: {FFFFFF}Çîíà êëàäà îáíàðóæåíà!", -1); reloadPointsState(); calculatePointsInZone()

        if settings.removeFlickerZone[0] then lua_thread.create(function() wait(2000); if state.zoneActive then removeGangZone(1023) end end) end

    end

end





function sampev.onServerMessage(color, text)

    local name = tostring(text or ""):match("^Âû óñïåøíî äîñòàëè èç êëàäà%s+(.+)$")

    if name then

        state.t_lastFullName = name

        state.t_lastFullNameTime = os.clock()

        if state.t_pendingSelect then t_flush_selection("chat"); state.t_lastActionTime = os.clock() end

    end

end



function updatePointsVisuals()

    if #state.points == 0 or state.license.status ~= "OK" then return end

    local pX, pY, pZ = getCharCoordinates(PLAYER_PED)

    for i = 1, #state.points do

        local point = state.points[i]

        if point then

            local should_process = true

            if isBlacklisted(point) then should_process = false end

            if settings.zoneOnly[0] and not isPointInsideZone(point.X, point.Y) then should_process = false end

            if should_process then

                local dist = getDistanceBetweenCoords3d(pX, pY, pZ, point.X, point.Y, point.Z)

                if dist <= settings.drawDistance[0] and not state.pool[i] and not state.finded[i] then

                    state.pool[i] = addShortRangeSpriteBlipForCoord(point.X, point.Y, point.Z, settings.blipIcon[0])

                elseif dist <= settings.checkDistance[0] and not state.finded[i] then

                    state.finded[i] = true

                    if state.pool[i] then removeBlip(state.pool[i]); state.pool[i] = nil end

                    if state.zoneActive and settings.zoneOnly[0] then

                        local foundCount = countFoundPoints(); printStringNow(string.format("Check: %d / %d", foundCount, state.pointsInZoneCount), 2000)

                    end

                elseif dist > settings.drawDistance[0] and (state.finded[i] or state.pool[i]) then

                    if state.pool[i] then removeBlip(state.pool[i]); state.pool[i] = nil end

                    if state.finded[i] then state.finded[i] = false end

                end

            elseif state.pool[i] then removeBlip(state.pool[i]); state.pool[i] = nil end

        end

    end

end



--[[---------------------------------------------------------------------------------------

                                        ÃËÀÂÍÛÉ ÖÈÊË È ÏÎÒÎÊÈ

-----------------------------------------------------------------------------------------]]

function onScriptUnload() 

    if sampIsChatCommandRegistered("mapk") then sampUnregisterChatCommand("mapk") end

    if sampIsChatCommandRegistered("addpoint") then sampUnregisterChatCommand("addpoint") end

    saveScriptData()

    clearAllVisuals() 

end



-- Ðèñóåì "Êðàñèâûå" ìàðêåðû (êðóãè)

function renderCustom3DMarkers()

    while true do

        wait(0)

        if settings.enabled[0] and settings.markers3D[0] and settings.markerType[0] == 1 and state.license.status == "OK" then

            local pX, pY, pZ = getCharCoordinates(PLAYER_PED)

            for i, point in ipairs(state.points) do

                if not isBlacklisted(point) then

                    if not settings.zoneOnly[0] or isPointInsideZone(point.X, point.Y) then

                        local dist = getDistanceBetweenCoords3d(pX, pY, pZ, point.X, point.Y, point.Z)

                        if dist <= settings.markerDrawDistance[0] then

                            local colorVec = state.finded[i] and settings.markerColorChecked or settings.markerColorNormal

                            local colorU32 = imgui.ColorConvertFloat4ToU32(imgui.ImVec4(colorVec[2], colorVec[1], colorVec[0], colorVec[3]))

                            drawCircleIn3d(point.X, point.Y, point.Z, settings.markerRadius[0], 36, 1.5, colorU32)

                        end

                    end

                end

            end

        end

    end

end



-- Óïðàâëåíèå "Ë¸ãêèìè" ìàðêåðàìè (createUser3dMarker)

function manageLightweightMarkers()

    while true do

        wait(250)



        local can_work = settings.enabled[0] and settings.markers3D[0] and settings.markerType[0] == 0 and state.license.status == "OK"

        

        if can_work then

            state.lightweightMarkersCleared[0] = false

            local pX, pY, pZ = getCharCoordinates(PLAYER_PED)

            local points_in_range = {}



            for i, point in ipairs(state.points) do

                if not isBlacklisted(point) then

                    if not settings.zoneOnly[0] or isPointInsideZone(point.X, point.Y) then

                        local dist = getDistanceBetweenCoords3d(pX, pY, pZ, point.X, point.Y, point.Z)

                        if dist <= settings.markerDrawDistance[0] then

                            points_in_range[i] = true

                            if not state.lightweightMarkers[i] then

                                state.lightweightMarkers[i] = createUser3dMarker(point.X, point.Y, point.Z + 1.5, 4) 

                            end

                        end

                    end

                end

            end



            for i, marker in pairs(state.lightweightMarkers) do

                if not points_in_range[i] then 

                    removeUser3dMarker(marker)

                    state.lightweightMarkers[i] = nil

                end

            end

        else

            if not state.lightweightMarkersCleared[0] then

                clearLightweightMarkers()

                state.lightweightMarkersCleared[0] = true

            end

        end

    end

end



function main()

    if not isSampfuncsLoaded() or not isSampLoaded() then return end

    while not isSampAvailable() do wait(0) end

    while not sampIsLocalPlayerSpawned() do wait(0) end



    loadScriptData()

    state.lastKnownSampNick = getSampNicknameSafe() or state.lastKnownSampNick

    checkVersionAsync()

    checkLicense()

    t_load_logs()

    sampAddChatMessage("{00FF00}[MapKlad]: {FFFFFF}Ñêðèïò çàãðóæåí! Àêòèâàöèÿ: {00FF00}/mapk", -1)



    sampRegisterChatCommand("mapk", function()

        if not state.updateRequired and state.license.status ~= "FAIL" and state.license.status ~= "EXPIRED" then

            state.mainWindowState[0] = not state.mainWindowState[0]

        else sampAddChatMessage("{FF4500}[MapKlad]: {FFFFFF}Ìåíþ íåäîñòóïíî â äàííîì ñîñòîÿíèè.", -1) end

    end)



    sampRegisterChatCommand("addpoint", cmd_addTestPoint)



    lua_thread.create(renderCustom3DMarkers)

    lua_thread.create(manageLightweightMarkers)



    while true do

        wait(50)

        if state.t_pendingSelect and (os.clock() - state.t_pendingSelect.t) > T_SELECTION_WAIT then

            t_flush_selection("timeout")

        end

        -- Çàâåðøåíèå ñåññèè êëàäà, åñëè îêíî íå ïåðåîòêðûëè çà 2 ñåê

        if state.t_waitingReopen and (os.clock() - state.t_lastActionTime) > 4.0 then

            if state.t_sessionActive then

                if state.t_digSucceeded then

                    t_finish_session()

                    t_chat("Êëàä âûêîïàí ïîëíîñòüþ")

                    state.t_digSucceeded = false

                else

                    -- çàêðûëè áåç óñïåøíîé ðàñêîïêè  íå ñ÷èòàåì êëàä

                    state.t_sessionActive = false

                end

            end

            state.t_waitingReopen = false

            state.t_prizeList = {}

            state.t_pendingSelect = nil

            state.t_lastFullName = nil

            state.t_currentSessionItems = {}

        end

        local can_work = settings.enabled[0] and state.license.status == "OK" and not state.updateRequired

        if can_work then

            state.visualsClearedOnDisable = false

            updatePointsVisuals()

        else

            if not state.visualsClearedOnDisable then clearAllVisuals(); state.visualsClearedOnDisable = true end

        end

        if not state.mainWindowState[0] then

            if not state.settingsSaved then saveScriptData(); state.settingsSaved = true end

        else state.settingsSaved = false end

    end

end



function getSampNicknameSafe()

    local ok, samp = pcall(require, 'samp')

    if not ok or not samp or not samp.isAvailable or not samp.isAvailable() then return nil end

    local ok2, id = pcall(samp.getPlayerIdByCharHandle, PLAYER_PED)

    if not ok2 or not id then return nil end

    local ok3, name = pcall(samp.getPlayerNickname, id)

    if not ok3 or not name or name == '' then
        return state.lastKnownSampNick
    end

    if type(name) == 'string' then
        name = name:gsub('%s+', ' '):gsub('^%s+', ''):gsub('%s+$', '')
    end

    state.lastKnownSampNick = name

    return state.lastKnownSampNick

end
