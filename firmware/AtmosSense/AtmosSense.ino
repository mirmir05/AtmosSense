#include <WiFi.h>
#include <HTTPClient.h>
#include <ArduinoJson.h>
#include <Wire.h>
#include <LiquidCrystal_I2C.h>
#include <DHT.h>

// ============================================================================
// 1. NETWORK & SERVER CONFIGURATION
// ============================================================================
const char* WIFI_SSID      = "<YOUR_WIFI_SSID>";
const char* WIFI_PASSWORD  = "<YOUR_WIFI_PASSWORD>";
const char* SERVER_URL     = "http://<HOST_IPV4>/atmossense/api/device_sync.php"; // Use your laptop's IPv4
const char* DEVICE_API_KEY = "DEVICE_API_KEY"; // Must match config/secrets.php
const char* DEVICE_CODE    = "ATMOS-01";

// ============================================================================
// 2. PIN DEFINITIONS (Left-Side Only, Conflict-Free Layout)
// ============================================================================
#define DHT_PWR_PIN    13
#define DHT_PIN        14
#define DHT_TYPE       DHT22
#define WATER_PWR_PIN  27
#define WATER_SIG_PIN  34
#define RELAY_1_PIN    25   // Cooling Fan (Active-LOW: LOW = ON, HIGH = OFF)
#define RELAY_2_PIN    26   // Mist Maker  (Active-LOW: LOW = ON, HIGH = OFF)
#define I2C_SDA_PIN    32
#define I2C_SCL_PIN    33

// ============================================================================
// 3. RUNTIME THRESHOLDS, CONTROL MODE & TIMING (Updated Dynamically from Web)
// ============================================================================
float  tempThreshold     = 30.0;
float  humidityMin       = 50.0;
float  humidityMax       = 75.0;
int    maxMistSeconds    = 180;
String controlMode       = "AUTO"; // "AUTO" or "MANUAL"
bool   manualFanOn       = false;
bool   manualMistOn      = false;
const int WATER_MIN      = 500;    // >= 500 is OK, < 500 is LOW

const unsigned long SENSOR_INTERVAL_MS   = 2000;  // Local control every 2s
const unsigned long SYNC_INTERVAL_MS     = 4000;  // Backend sync every 4s (< 15s stale limit)
const unsigned long WIFI_RETRY_MS        = 10000; // Non-blocking Wi-Fi retry every 10s
const unsigned long MIST_COOLDOWN_MS     = 60000; // 60s safety cooldown after mist timeout

// ============================================================================
// 4. HARDWARE OBJECTS & STATE VARIABLES
// ============================================================================
DHT dht(DHT_PIN, DHT_TYPE);
LiquidCrystal_I2C lcd(0x27, 16, 2);

unsigned long lastSensorMs    = 0;
unsigned long lastSyncMs      = 0;
unsigned long lastWifiRetryMs = 0;

bool          fanOn           = false;
bool          mistOn          = false;
bool          mistTimedOut    = false;
unsigned long mistStartMs     = 0;
unsigned long mistTimeoutAtMs = 0;

float  lastTemp        = NAN;
float  lastHum         = NAN;
int    lastWaterVal    = 0;
bool   waterOk         = true;
String systemState     = "IDLE";
String faultReason     = "";
bool   pendingAckFlag  = false;

// ============================================================================
// HELPER: Apply Active-LOW Relay Outputs Safely
// ============================================================================
void applyRelays() {
  digitalWrite(RELAY_1_PIN, fanOn  ? LOW : HIGH);
  digitalWrite(RELAY_2_PIN, mistOn ? LOW : HIGH);
}

// ============================================================================
// HELPER: Update 16x2 I2C LCD Without Flicker
// ============================================================================
void updateLcd() {
  char line0[17];
  char line1[17];
  char wifiChar = (WiFi.status() == WL_CONNECTED) ? '*' : '!';

  if (isnan(lastTemp) || isnan(lastHum)) {
    snprintf(line0, sizeof(line0), "DHT22 FAULT!   %c", wifiChar);
  } else {
    snprintf(line0, sizeof(line0), "T:%4.1fC H:%3.0f%% %c", lastTemp, lastHum, wifiChar);
  }

  const char* stateShort = "IDLE";
  if (systemState == "FAULT") stateShort = "FLT ";
  else if (controlMode == "MANUAL") stateShort = "MAN ";
  else if (systemState == "ACTIVE") stateShort = "ACT ";

  snprintf(
    line1, sizeof(line1),
    "%-4s F:%d M:%d %s",
    stateShort,
    fanOn ? 1 : 0,
    mistOn ? 1 : 0,
    waterOk ? "WOK" : "WLO"
  );

  lcd.setCursor(0, 0);
  lcd.print(line0);
  lcd.setCursor(0, 1);
  lcd.print(line1);
}

// ============================================================================
// STEP A: Local Sensing, State Machine & Independent Fail-Safes
// ============================================================================
void readSensorsAndControl() {
  unsigned long now = millis();

  // 1. Read DHT22
  lastTemp = dht.readTemperature();
  lastHum  = dht.readHumidity();

  // 2. Read Water Sensor (Pulsed Power to prevent corrosion)
  digitalWrite(WATER_PWR_PIN, HIGH);
  delay(10);
  lastWaterVal = analogRead(WATER_SIG_PIN);
  digitalWrite(WATER_PWR_PIN, LOW);
  waterOk = (lastWaterVal >= WATER_MIN);

  // Reset mist timeout cooldown if elapsed
  if (mistTimedOut && (now - mistTimeoutAtMs >= MIST_COOLDOWN_MS)) {
    mistTimedOut = false;
  }

  // If Wi-Fi drops, revert to AUTO so the chamber self-regulates safely
  if (WiFi.status() != WL_CONNECTED && controlMode == "MANUAL") {
    controlMode = "AUTO";
  }

  // 3. Evaluate Fail-Safes & 3-State Machine (IDLE / ACTIVE / FAULT)
  bool prevMistOn = mistOn;
  faultReason = "";

  if (isnan(lastTemp) || isnan(lastHum)) {
    // Sensor failure: safe shutdown of both actuators
    fanOn       = false;
    mistOn      = false;
    systemState = "FAULT";
    faultReason = "DHT22_FAIL";
  } else {
    // Cooling Fan control (Manual override or Auto threshold)
    if (controlMode == "MANUAL") {
      fanOn = manualFanOn;
    } else {
      fanOn = (lastTemp > tempThreshold);
    }

    // Mist Maker control with dry-run & timeout protection (enforced in BOTH modes)
    if (!waterOk) {
      mistOn      = false;
      systemState = "FAULT";
      faultReason = "LOW WATER";
    } else if (mistTimedOut) {
      mistOn      = false;
      systemState = "FAULT";
      faultReason = "MIST_TIMEOUT";
    } else {
      if (controlMode == "MANUAL") {
        mistOn = manualMistOn;
      } else {
        // Hysteresis band: turn ON below humidityMin, turn OFF at/above humidityMax
        if (lastHum < humidityMin) {
          mistOn = true;
        } else if (lastHum >= humidityMax) {
          mistOn = false;
        }
      }

      // Track continuous mist runtime for actuator timeout protection
      if (mistOn && !prevMistOn) {
        mistStartMs = now;
      }
      if (mistOn && (now - mistStartMs >= (unsigned long)maxMistSeconds * 1000UL)) {
        mistOn          = false;
        mistTimedOut    = true;
        mistTimeoutAtMs = now;
        systemState     = "FAULT";
        faultReason     = "MIST_TIMEOUT";
      } else {
        systemState = (fanOn || mistOn) ? "ACTIVE" : "IDLE";
      }
    }
  }

  applyRelays();
  updateLcd();

  // Print local diagnostics to Serial Monitor
  Serial.print("[LOCAL] ["); Serial.print(controlMode); Serial.print("] T:");
  if (isnan(lastTemp)) Serial.print("NaN"); else Serial.print(lastTemp, 1);
  Serial.print("C | H:");
  if (isnan(lastHum)) Serial.print("NaN"); else Serial.print(lastHum, 1);
  Serial.print("% | W:"); Serial.print(lastWaterVal);
  Serial.print(waterOk ? " (OK)" : " (LOW)");
  Serial.print(" | State:"); Serial.print(systemState);
  Serial.print(" | Fan:"); Serial.print(fanOn ? "ON" : "OFF");
  Serial.print(" | Mist:"); Serial.println(mistOn ? "ON" : "OFF");
}

// ============================================================================
// STEP B: Two-Way JSON Sync with api/device_sync.php
// ============================================================================
void syncWithBackend() {
  if (WiFi.status() != WL_CONNECTED) {
    Serial.println("[SYNC] Skipped — Wi-Fi offline (local AUTO control active).");
    return;
  }

  HTTPClient http;
  http.begin(SERVER_URL);
  http.setTimeout(5000);
  http.addHeader("Content-Type", "application/json");
  http.addHeader("X-Device-Key", DEVICE_API_KEY);

  // Build JSON payload matching api/device_sync.php
  JsonDocument reqDoc;
  reqDoc["device_code"]  = DEVICE_CODE;
  if (isnan(lastTemp)) reqDoc["temperature"] = nullptr; else reqDoc["temperature"] = round(lastTemp * 10.0) / 10.0;
  if (isnan(lastHum))  reqDoc["humidity"]    = nullptr; else reqDoc["humidity"]    = round(lastHum * 10.0) / 10.0;
  reqDoc["water_level"]  = waterOk ? "OK" : "LOW";
  reqDoc["fan_status"]   = fanOn   ? "ON" : "OFF";
  reqDoc["mist_status"]  = mistOn  ? "ON" : "OFF";
  reqDoc["system_state"] = systemState;
  if (faultReason.length() > 0) reqDoc["fault_reason"] = faultReason; else reqDoc["fault_reason"] = nullptr;
  reqDoc["settings_ack"] = pendingAckFlag ? 1 : 0;

  String body;
  serializeJson(reqDoc, body);

  int httpCode = http.POST(body);
  if (httpCode >= 200 && httpCode < 300) {
    String response = http.getString();
    JsonDocument resDoc;
    DeserializationError err = deserializeJson(resDoc, response);

    if (!err && resDoc["success"] == true) {
      JsonObject ds = resDoc["device_settings"];
      if (!ds.isNull()) {
        float newTemp      = ds["temp_threshold"]   | tempThreshold;
        float newHMin      = ds["humidity_min"]     | humidityMin;
        float newHMax      = ds["humidity_max"]     | humidityMax;
        int   newMist      = ds["max_mist_seconds"] | maxMistSeconds;
        const char* mode   = ds["control_mode"]     | "AUTO";
        const char* mFan   = ds["manual_fan"]       | "OFF";
        const char* mMist  = ds["manual_mist"]      | "OFF";
        const char* ackStatus = ds["ack_status"]    | "ACKNOWLEDGED";

        // Apply latest thresholds & mode from server
        tempThreshold  = newTemp;
        humidityMin    = newHMin;
        humidityMax    = newHMax;
        maxMistSeconds = newMist;
        controlMode    = (strcmp(mode, "MANUAL") == 0) ? "MANUAL" : "AUTO";
        manualFanOn    = (strcmp(mFan, "ON") == 0);
        manualMistOn   = (strcmp(mMist, "ON") == 0);

        if (strcmp(ackStatus, "PENDING") == 0) {
          // Queue ACK for next sync so backend flips PENDING -> ACKNOWLEDGED
          pendingAckFlag = true;
          mistTimedOut   = false; // Allow mist retry on operator config update
          Serial.printf("[SYNC] Settings applied (Mode:%s, T<=%.1f, H:%.1f-%.1f, ManFan:%s, ManMist:%s). Queuing ACK=1.\n",
                        controlMode.c_str(), tempThreshold, humidityMin, humidityMax, mFan, mMist);
        } else {
          if (pendingAckFlag) {
            Serial.println("[SYNC] Settings ACKNOWLEDGED by server.");
          }
          pendingAckFlag = false;
        }
      }
    } else {
      Serial.println("[SYNC] JSON parse error or success=false.");
    }
  } else {
    Serial.printf("[SYNC] HTTP error: %d (%s)\n", httpCode, http.errorToString(httpCode).c_str());
  }

  http.end();
}

// ============================================================================
// SETUP & MAIN NON-BLOCKING LOOP
// ============================================================================
void setup() {
  Serial.begin(115200);

  // Initialize Relays OFF immediately (Active-LOW)
  pinMode(RELAY_1_PIN, OUTPUT);
  pinMode(RELAY_2_PIN, OUTPUT);
  digitalWrite(RELAY_1_PIN, HIGH);
  digitalWrite(RELAY_2_PIN, HIGH);

  // Power DHT22 via GPIO 13
  pinMode(DHT_PWR_PIN, OUTPUT);
  digitalWrite(DHT_PWR_PIN, HIGH);

  // Initialize Water Sensor Power OFF
  pinMode(WATER_PWR_PIN, OUTPUT);
  digitalWrite(WATER_PWR_PIN, LOW);

  // Initialize I2C LCD on custom pins (D32 SDA, D33 SCL)
  delay(200);
  Wire.begin(I2C_SDA_PIN, I2C_SCL_PIN);
  lcd.init();
  lcd.backlight();
  lcd.setCursor(0, 0);
  lcd.print("AtmosSense Boot ");
  lcd.setCursor(0, 1);
  lcd.print("Wi-Fi Init...   ");

  // Connect to 2.4GHz Wi-Fi (non-blocking timeout of 10s so local control always starts)
  WiFi.mode(WIFI_STA);
  WiFi.begin(WIFI_SSID, WIFI_PASSWORD);
  unsigned long startAttempt = millis();
  while (WiFi.status() != WL_CONNECTED && millis() - startAttempt < 10000) {
    delay(250);
    Serial.print(".");
  }
  Serial.println();

  if (WiFi.status() == WL_CONNECTED) {
    Serial.print("[WIFI] Connected! IP: ");
    Serial.println(WiFi.localIP());
    lcd.setCursor(0, 1);
    lcd.print("Wi-Fi Connected ");
  } else {
    Serial.println("[WIFI] Offline mode — will retry in background.");
    lcd.setCursor(0, 1);
    lcd.print("Offline Mode    ");
  }

  // Wait for DHT22 stabilization
  delay(2000);
  dht.begin();
  lcd.clear();
}

void loop() {
  unsigned long now = millis();

  // 1. Background Wi-Fi Reconnect (never blocks local safety control)
  if (WiFi.status() != WL_CONNECTED && (now - lastWifiRetryMs >= WIFI_RETRY_MS)) {
    lastWifiRetryMs = now;
    Serial.println("[WIFI] Reconnecting...");
    WiFi.disconnect();
    WiFi.begin(WIFI_SSID, WIFI_PASSWORD);
  }

  // 2. Local Sensor Read + Actuator Control + LCD Update (every 2s)
  if (now - lastSensorMs >= SENSOR_INTERVAL_MS) {
    lastSensorMs = now;
    readSensorsAndControl();
  }

  // 3. Backend HTTP Sync (every 4s)
  if (now - lastSyncMs >= SYNC_INTERVAL_MS) {
    lastSyncMs = now;
    syncWithBackend();
  }
}