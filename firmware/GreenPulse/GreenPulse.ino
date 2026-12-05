#include <WiFi.h>
#include <HTTPClient.h>
#include <WiFiClientSecure.h>
#include <ArduinoJson.h>
#include <Wire.h>
#include <DHT.h>
#include <OneWire.h>
#include <DallasTemperature.h>
#include <Adafruit_ADS1X15.h>
#include <Preferences.h>
#include <time.h>
#include <math.h>
#include "secrets.h"
#include "Transport.h"
#include "Calibration.h"

// ==========================================
// GREENPULSE SMART LETTUCE GREENHOUSE
// VERSION WITHOUT TDS SENSOR
// ==========================================

// Wi-Fi/device credentials: secrets.h (ignored by Git).
// API endpoint and TLS settings: Transport.h.

// ==========================================
// PIN CONFIGURATION
// ==========================================

#define DHT_PIN 4
#define DHT_TYPE DHT22
#define DS18B20_PIN 5
#define SDA_PIN 21
#define SCL_PIN 22
#define RELAY_PIN 26

// ACTIVE LOW RELAY
#define RELAY_ON LOW
#define RELAY_OFF HIGH

const int FAN_ACTUATOR_ID = 1;

// ==========================================
// CALIBRATED PH CONSTANTS
// ==========================================

// The verified conversion and divider are defined together in Calibration.h.

// ==========================================
// DEFAULT TEMPERATURE THRESHOLDS
// Updated automatically from the dashboard
// ==========================================

float fanOnTemp = 24.0;
float fanOffTemp = 18.0;

// ==========================================
// TIME SETTINGS
// ==========================================

const unsigned long SENSOR_INTERVAL = 5000;
const unsigned long TELEMETRY_INTERVAL = 15000;
const unsigned long COMMAND_INTERVAL = 3000;
const unsigned long HEARTBEAT_INTERVAL = 30000;
const unsigned long WIFI_RETRY_INTERVAL = 30000;
const unsigned long API_TIMEOUT = 15000;

const unsigned long MAX_MANUAL_RUN = 120000;
const unsigned long MIN_COOLDOWN = 15000;

// ==========================================
// SENSOR OBJECTS
// ==========================================

DHT dht(DHT_PIN, DHT_TYPE);

OneWire oneWire(DS18B20_PIN);
DallasTemperature waterSensor(&oneWire);

Adafruit_ADS1115 ads;
Preferences preferences;

SemaphoreHandle_t stateMutex;

// ==========================================
// SENSOR VARIABLES
// ==========================================

float airTemp = NAN;
float humidity = NAN;
float waterTemp = NAN;

float phADCVoltage = NAN;
float phVoltage = NAN;
float phValue = NAN;

bool adsReady = false;
bool preferencesReady = false;

// ==========================================
// SYSTEM VARIABLES
// ==========================================

bool fanOn = false;
bool automaticMode = true;
bool apiOnline = false;

unsigned long lastSensorRead = 0;
unsigned long lastValidAir = 0;

unsigned long lastTelemetry = 0;
unsigned long lastCommandPoll = 0;
unsigned long lastHeartbeat = 0;
unsigned long lastWiFiRetry = 0;
unsigned long lastApiContact = 0;

unsigned long manualStarted = 0;
unsigned long manualDuration = MAX_MANUAL_RUN;

unsigned long lastFanOff = 0;
unsigned long fanCooldown = MIN_COOLDOWN;

unsigned long stateVersion = 1;
unsigned long reportedVersion = 0;

long lastProcessedCommand = 0;
long pendingAckId = 0;
bool pendingAckState = false;

// ==========================================
// FAN CONTROL
// Call while holding stateMutex
// ==========================================

void setFan(bool on) {

  if (fanOn == on) {
    return;
  }

  digitalWrite(
    RELAY_PIN,
    on ? RELAY_ON : RELAY_OFF
  );

  fanOn = on;
  stateVersion++;

  if (!on) {
    lastFanOff = millis();
  }

  Serial.print("FAN STATE: ");
  Serial.println(on ? "ON" : "OFF");
}

bool cooldownFinished() {

  return millis() - lastFanOff >= fanCooldown;
}

void setAutomaticMode(bool enabled) {

  if (automaticMode != enabled) {
    automaticMode = enabled;
    stateVersion++;
  }
}

void automaticFanControl() {

  if (!automaticMode) {
    return;
  }

  if (!isfinite(airTemp) ||
      millis() - lastValidAir >= 15000) {

    setFan(false);
    return;
  }

  if (airTemp >= fanOnTemp) {

    if (cooldownFinished()) {
      setFan(true);
    }

  } else if (airTemp <= fanOffTemp) {

    setFan(false);
  }

  // Between the two thresholds,
  // retain the previous fan state.
}

// ==========================================
// INDEPENDENT SAFETY TASK
// ==========================================

void safetyTask(void* parameter) {

  while (true) {

    xSemaphoreTake(stateMutex, portMAX_DELAY);

    bool connectionLost =
      WiFi.status() != WL_CONNECTED ||
      !apiOnline ||
      millis() - lastApiContact >= API_TIMEOUT;

    if (connectionLost) {

      apiOnline = false;

      setFan(false);
      setAutomaticMode(true);

    } else if (!automaticMode && fanOn) {

      if (millis() - manualStarted >=
          manualDuration) {

        setFan(false);
        setAutomaticMode(true);

        Serial.println(
          "MANUAL TIMER EXPIRED"
        );

        Serial.println(
          "RETURNED TO AUTOMATIC MODE"
        );
      }

    } else if (automaticMode) {

      automaticFanControl();
    }

    xSemaphoreGive(stateMutex);

    vTaskDelay(pdMS_TO_TICKS(50));
  }
}

// ==========================================
// PH SENSOR READING
// ==========================================

float readPHADCVoltage() {

  float total = 0;

  for (int i = 0; i < 30; i++) {

    int16_t raw =
      ads.readADC_SingleEnded(0);

    total += ads.computeVolts(raw);

    delay(20);
  }

  return total / 30.0;
}

float calculatePH(float voltage) {

  if (!PH_CALIBRATED || !isfinite(PH_SLOPE) || PH_SLOPE == 0 ||
      !isfinite(PH_OFFSET) || !isfinite(voltage) ||
      voltage < 0 ||
      voltage > 5.2) {

    return NAN;
  }

  float value =
    PH_SLOPE * voltage + PH_OFFSET;

  if (value < 0 || value > 14) {
    return NAN;
  }

  return value;
}

// ==========================================
// READ ALL SENSORS
// ==========================================

void readSensors() {

  float newAir = dht.readTemperature();
  float newHumidity = dht.readHumidity();

  if (!isfinite(newAir) ||
      newAir < -40 ||
      newAir > 80) {

    newAir = NAN;
  }

  if (!isfinite(newHumidity) ||
      newHumidity < 0 ||
      newHumidity > 100) {

    newHumidity = NAN;
  }

  // WATER TEMPERATURE

  waterSensor.requestTemperatures();

  float newWater =
    waterSensor.getTempCByIndex(0);

  if (newWater == DEVICE_DISCONNECTED_C ||
      !isfinite(newWater) ||
      newWater < 0 ||
      newWater > 50) {

    newWater = NAN;
  }

  // PH SENSOR

  float newADC = NAN;
  float newPHVoltage = NAN;
  float newPH = NAN;

  Wire.beginTransmission(0x48);

  bool adcConnected =
    Wire.endTransmission() == 0;

  if (!adcConnected) {
    adsReady = false;
  }

  if (!adsReady && adcConnected) {

    adsReady = ads.begin(0x48);

    if (adsReady) {
      ads.setGain(GAIN_ONE);
    }
  }

  if (adsReady) {

    newADC = readPHADCVoltage();

    newPHVoltage =
      newADC * PH_DIVIDER;

    newPH = calculatePH(newPHVoltage);
  }

  // UPDATE SHARED SENSOR VALUES

  xSemaphoreTake(stateMutex, portMAX_DELAY);

  airTemp = newAir;
  humidity = newHumidity;
  waterTemp = newWater;

  phADCVoltage = newADC;
  phVoltage = newPHVoltage;
  phValue = newPH;

  if (isfinite(airTemp)) {
    lastValidAir = millis();
  }

  xSemaphoreGive(stateMutex);
}

// ==========================================
// WIFI CONNECTION
// ==========================================

void connectWiFi() {

  WiFi.disconnect();

  delay(500);

  Serial.println();
  Serial.print("Connecting to WiFi: ");
  Serial.println(WIFI_SSID);

  WiFi.begin(WIFI_SSID, WIFI_PASSWORD);

  unsigned long started = millis();

  while (WiFi.status() != WL_CONNECTED &&
         millis() - started < 20000) {

    delay(500);
    Serial.print(".");
  }

  Serial.println();

  if (WiFi.status() == WL_CONNECTED) {

    Serial.println("WIFI CONNECTED!");
    configTime(0, 0, "pool.ntp.org", "time.google.com");

    Serial.print("ESP32 IP: ");
    Serial.println(WiFi.localIP());

    Serial.print("Signal Strength: ");
    Serial.print(WiFi.RSSI());
    Serial.println(" dBm");

  } else {

    Serial.println("WIFI CONNECTION FAILED");

    WiFi.disconnect();
  }

  lastWiFiRetry = millis();
}

// ==========================================
// HTTP API REQUEST
// ==========================================

int apiRequest(
  const char* method,
  const char* endpoint,
  const String& body,
  String& response
) {

  response = "";

  if (WiFi.status() != WL_CONNECTED) {
    return -1;
  }

  WiFiClient client;
  WiFiClientSecure secureClient;
  HTTPClient http;

  String url =
    String(API_BASE) + endpoint;

  bool started = false;
  if (url.startsWith("https://")) {
    if (!API_ROOT_CA[0] || time(nullptr) < 1700000000) {
      Serial.println("[TLS] Trusted CA and synchronized clock required.");
      return -1;
    }
    secureClient.setCACert(API_ROOT_CA);
    started = http.begin(secureClient, url);
  } else if (url.startsWith("http://") && ALLOW_LOCAL_HTTP) {
    started = http.begin(client, url);
  }
  if (!started) return -1;

  http.setConnectTimeout(5000);
  http.setTimeout(8000);

  http.addHeader(
    "Authorization",
    String("Bearer ") + DEVICE_KEY
  );

  http.addHeader(
    "Accept",
    "application/json"
  );

  int httpCode;

  if (strcmp(method, "POST") == 0) {

    http.addHeader(
      "Content-Type",
      "application/json"
    );

    httpCode = http.POST(body);

  } else {

    httpCode = http.GET();
  }

  if (httpCode > 0) {
    response = http.getString();
  }

  http.end();

  Serial.print("[API] ");
  Serial.print(method);
  Serial.print(" ");
  Serial.print(endpoint);
  Serial.print(" -> ");
  Serial.println(httpCode);

  xSemaphoreTake(stateMutex, portMAX_DELAY);

  if (httpCode >= 200 && httpCode < 300) {

    apiOnline = true;
    lastApiContact = millis();

  } else if (httpCode == 401 ||
             httpCode == 403) {

    apiOnline = false;
  }

  xSemaphoreGive(stateMutex);

  if (httpCode < 0) {

    Serial.println(
      HTTPClient::errorToString(httpCode)
    );

  } else if (httpCode >= 400) {

    Serial.println(response);
  }

  return httpCode;
}

// ==========================================
// SEND TELEMETRY WITHOUT TDS
// ==========================================

void sendTelemetry() {

  xSemaphoreTake(stateMutex, portMAX_DELAY);

  float t = airTemp;
  float h = humidity;
  float w = waterTemp;
  float p = phValue;
  float v = phVoltage;

  xSemaphoreGive(stateMutex);

  // Send each valid measurement independently; a failed probe must not
  // suppress the air or water readings. Never synthesize TDS values.
  JsonDocument doc;
  if (isfinite(t)) doc["temperature"] = t;
  if (isfinite(h)) doc["humidity"] = h;
  if (isfinite(p)) doc["ph"] = p;
  if (isfinite(w)) doc["water_temperature"] = w;
  if (isfinite(v) && v >= 0 && v <= 5.2) doc["ph_voltage"] = v;
  if (doc.size() == 0) {
    Serial.println("[TELEMETRY] No valid sensor readings.");
    return;
  }
  doc["diagnostics"]["ph"]["calibrated"] = PH_CALIBRATED;
  doc["diagnostics"]["ph"]["slope"] = PH_SLOPE;
  doc["diagnostics"]["ph"]["offset"] = PH_OFFSET;
  doc["diagnostics"]["ph"]["voltage_divider"] = PH_DIVIDER;
  if (PH_CALIBRATED_AT[0]) {
    doc["diagnostics"]["ph"]["calibrated_at"] = PH_CALIBRATED_AT;
  }

  String body;
  serializeJson(doc, body);

  Serial.println("Sending Sensor Data:");
  Serial.println(body);

  String response;

  int code = apiRequest(
    "POST",
    "/device/telemetry",
    body,
    response
  );

  if (code == 201) {

    Serial.println(
      "SENSOR DATA SAVED SUCCESSFULLY!"
    );

  } else if (code == 422) {

    Serial.println(
      "API VALIDATION FAILED."
    );

    Serial.println(
      "Check backend requirements."
    );

  } else {

    Serial.println(
      "TELEMETRY UPLOAD FAILED."
    );
  }
}

// ==========================================
// REPORT FAN STATE
// ==========================================

void reportFanState() {

  xSemaphoreTake(stateMutex, portMAX_DELAY);

  bool currentOn = fanOn;
  bool currentAuto = automaticMode;
  unsigned long version = stateVersion;

  xSemaphoreGive(stateMutex);

  JsonDocument doc;

  doc["id"] = FAN_ACTUATOR_ID;
  doc["mode"] = currentAuto ? "auto" : "manual";
  doc["on"] = currentOn;

  String body;
  serializeJson(doc, body);

  String response;

  int code = apiRequest(
    "POST",
    "/device/state",
    body,
    response
  );

  if (code >= 200 && code < 300) {

    reportedVersion = version;

    Serial.println(
      "FAN STATE REPORTED."
    );
  }
}

// ==========================================
// ACKNOWLEDGE DASHBOARD COMMAND
// ==========================================

int acknowledgeCommand(long id, bool on) {

  JsonDocument doc;

  doc["id"] = id;
  doc["on"] = on;

  String body;
  serializeJson(doc, body);

  String response;

  return apiRequest(
    "POST",
    "/device/commands/ack",
    body,
    response
  );
}

// ==========================================
// UTC TIMESTAMP PARSER
// ==========================================

time_t parseUTC(const char* value) {

  if (!value || strlen(value) < 19) {
    return 0;
  }

  int year, month, day;
  int hour, minute, second;
  char separator;

  if (sscanf(
      value,
      "%d-%d-%d%c%d:%d:%d",
      &year,
      &month,
      &day,
      &separator,
      &hour,
      &minute,
      &second
    ) != 7) {

    return 0;
  }

  struct tm t = {};

  t.tm_year = year - 1900;
  t.tm_mon = month - 1;
  t.tm_mday = day;
  t.tm_hour = hour;
  t.tm_min = minute;
  t.tm_sec = second;
  t.tm_isdst = 0;

  return mktime(&t);
}

// ==========================================
// PROCESS COMMANDS
// ==========================================

void pollCommands() {

  String response;

  unsigned long requestStarted = millis();

  int code = apiRequest(
    "GET",
    "/device/commands",
    "",
    response
  );

  if (code != 200) {
    return;
  }

  JsonDocument doc;

  DeserializationError error =
    deserializeJson(doc, response);

  if (error) {

    Serial.println("JSON PARSING ERROR");
    return;
  }

  // UPDATE TEMPERATURE THRESHOLDS

  for (JsonObject threshold :
       doc["thresholds"].as<JsonArray>()) {

    const char* key =
      threshold["key"] | "";

    if (strcmp(key, "temperature") == 0) {

      float low = threshold["low"].as<float>();
      float high = threshold["high"].as<float>();

      if (low >= 10 &&
          high <= 40 &&
          low < high) {

        xSemaphoreTake(
          stateMutex,
          portMAX_DELAY
        );

        fanOffTemp = low;
        fanOnTemp = high;

        xSemaphoreGive(stateMutex);
      }
    }
  }

  time_t serverTime = parseUTC(
    doc["server_time"] | ""
  );

  if (serverTime <= 0) {
    return;
  }

  // PROCESS COOLING FAN COMMANDS

  for (JsonObject command :
       doc["commands"].as<JsonArray>()) {

    int actuatorId =
      command["actuator_id"].as<int>();

    // Water pump and other actuators
    // are not connected.

    if (actuatorId != FAN_ACTUATOR_ID) {
      continue;
    }

    long commandId =
      command["id"].as<long>();

    if (commandId <= 0) {
      continue;
    }

    time_t expires = parseUTC(
      command["expires_at"] | ""
    );

    long remainingSeconds =
      (long)(expires - serverTime);

    unsigned long elapsed =
      millis() - requestStarted;

    if (remainingSeconds <= 0 ||
        remainingSeconds > 60 ||
        (long)(remainingSeconds * 1000L)
          <= (long)elapsed + 6000L) {

      Serial.println(
        "COMMAND EXPIRED OR NEAR EXPIRY."
      );

      continue;
    }

    // Retry acknowledgment without
    // restarting the physical relay timer.

    if (commandId == pendingAckId) {

      int ack = acknowledgeCommand(
        pendingAckId,
        pendingAckState
      );

      if (ack == 200) {

        pendingAckId = 0;

      } else if (ack == 409 ||
                 ack == 401 ||
                 ack == 403 ||
                 ack == 404) {

        pendingAckId = 0;

        xSemaphoreTake(
          stateMutex,
          portMAX_DELAY
        );

        setFan(false);
        setAutomaticMode(true);
        apiOnline = false;

        xSemaphoreGive(stateMutex);
      }

      continue;
    }

    // Prevent replay after a restart.

    if (commandId <= lastProcessedCommand) {
      continue;
    }

    if (!preferencesReady) {

      Serial.println(
        "COMMAND STORAGE UNAVAILABLE."
      );

      continue;
    }

    const char* mode =
      command["mode"] | "";

    int desired =
      command["desired_on"].as<int>();

    long duration =
      command["duration_seconds"].as<long>();

    long cooldown =
      command["cooldown_seconds"].as<long>();

    if (strcmp(mode, "auto") != 0 &&
        strcmp(mode, "manual") != 0) {

      continue;
    }

    if (desired != 0 && desired != 1) {
      continue;
    }

    bool isAuto =
      strcmp(mode, "auto") == 0;

    bool desiredOn = desired == 1;

    xSemaphoreTake(stateMutex, portMAX_DELAY);

    bool eligible =
      apiOnline &&
      WiFi.status() == WL_CONNECTED &&
      millis() - lastApiContact < API_TIMEOUT;

    if (!isAuto && desiredOn) {

      eligible =
        eligible &&
        !fanOn &&
        cooldownFinished() &&
        duration > 0;
    }

    xSemaphoreGive(stateMutex);

    if (!eligible) {

      Serial.println(
        "COMMAND BLOCKED BY SAFETY RULE."
      );

      continue;
    }

    // Store ID before operating hardware.
    // A reboot cannot restart this command.

    if (preferences.putLong(
          "lastCmd", commandId
        ) != sizeof(long)) {

      Serial.println(
        "COMMAND STORAGE FAILED."
      );

      continue;
    }

    lastProcessedCommand = commandId;

    xSemaphoreTake(stateMutex, portMAX_DELAY);

    // Recheck safety after writing storage.

    elapsed = millis() - requestStarted;

    eligible =
      apiOnline &&
      WiFi.status() == WL_CONNECTED &&
      millis() - lastApiContact < API_TIMEOUT &&
      remainingSeconds * 1000L >
        (long)elapsed + 6000L;

    if (!isAuto && desiredOn) {

      eligible =
        eligible &&
        !fanOn &&
        cooldownFinished();
    }

    if (!eligible) {

      xSemaphoreGive(stateMutex);
      continue;
    }

    fanCooldown =
      constrain(cooldown, 15L, 3600L)
      * 1000UL;

    if (isAuto) {

      setAutomaticMode(true);

      automaticFanControl();

    } else {

      setAutomaticMode(false);

      if (desiredOn) {

        manualStarted = millis();

        manualDuration =
          constrain(duration, 1L, 120L)
          * 1000UL;

        setFan(true);

      } else {

        setFan(false);
      }
    }

    pendingAckId = commandId;
    pendingAckState = fanOn;

    xSemaphoreGive(stateMutex);

    int ack = acknowledgeCommand(
      pendingAckId,
      pendingAckState
    );

    if (ack == 200) {

      pendingAckId = 0;

      Serial.println(
        "COMMAND ACKNOWLEDGED!"
      );

    } else if (ack == 409 ||
               ack == 401 ||
               ack == 403 ||
               ack == 404) {

      pendingAckId = 0;

      xSemaphoreTake(
        stateMutex,
        portMAX_DELAY
      );

      setFan(false);
      setAutomaticMode(true);
      apiOnline = false;

      xSemaphoreGive(stateMutex);
    }
  }
}

// ==========================================
// NETWORK TASK
// ==========================================

void networkTask(void* parameter) {

  connectWiFi();

  while (true) {

    if (WiFi.status() != WL_CONNECTED) {

      xSemaphoreTake(
        stateMutex,
        portMAX_DELAY
      );

      apiOnline = false;

      xSemaphoreGive(stateMutex);

      if (millis() - lastWiFiRetry >=
          WIFI_RETRY_INTERVAL) {

        connectWiFi();
      }

    } else {

      // POLL DASHBOARD COMMANDS

      if (millis() - lastCommandPoll >=
          COMMAND_INTERVAL) {

        lastCommandPoll = millis();

        pollCommands();
      }

      // SEND TELEMETRY

      if (millis() - lastTelemetry >=
          TELEMETRY_INTERVAL) {

        lastTelemetry = millis();

        sendTelemetry();
      }

      // REPORT FAN STATE / HEARTBEAT

      xSemaphoreTake(
        stateMutex,
        portMAX_DELAY
      );

      unsigned long currentVersion =
        stateVersion;

      bool online = apiOnline;

      xSemaphoreGive(stateMutex);

      if (online &&
          (millis() - lastHeartbeat >=
            HEARTBEAT_INTERVAL ||
           currentVersion != reportedVersion)) {

        lastHeartbeat = millis();

        reportFanState();
      }
    }

    vTaskDelay(pdMS_TO_TICKS(250));
  }
}

// ==========================================
// SERIAL MONITOR HELPER
// ==========================================

void printSensor(
  const char* label,
  float value,
  const char* unit,
  int decimals
) {

  Serial.print(label);

  if (!isfinite(value)) {

    Serial.println("UNAVAILABLE");

  } else {

    Serial.print(value, decimals);
    Serial.print(" ");
    Serial.println(unit);
  }
}

// ==========================================
// SERIAL MONITOR DISPLAY
// ==========================================

void displayStatus() {

  xSemaphoreTake(stateMutex, portMAX_DELAY);

  float t = airTemp;
  float h = humidity;
  float w = waterTemp;
  float adc = phADCVoltage;
  float v = phVoltage;
  float ph = phValue;

  float high = fanOnTemp;
  float low = fanOffTemp;

  bool online = apiOnline;
  bool fan = fanOn;
  bool autoMode = automaticMode;

  unsigned long elapsed =
    millis() - manualStarted;

  unsigned long remaining =
    elapsed < manualDuration
      ? manualDuration - elapsed
      : 0;

  xSemaphoreGive(stateMutex);

  Serial.println();
  Serial.println("====================================");
  Serial.println(" GREENPULSE SMART LETTUCE GREENHOUSE");
  Serial.println("====================================");

  Serial.println(" NETWORK STATUS");
  Serial.println("------------------------------------");

  Serial.print("WiFi: ");

  Serial.println(
    WiFi.status() == WL_CONNECTED
      ? "CONNECTED"
      : "DISCONNECTED"
  );

  Serial.print("API Server: ");

  Serial.println(
    online ? "ONLINE" : "OFFLINE"
  );

  Serial.print("ESP32 IP: ");
  Serial.println(WiFi.localIP());

  if (WiFi.status() == WL_CONNECTED) {

    Serial.print("Signal Strength: ");
    Serial.print(WiFi.RSSI());
    Serial.println(" dBm");
  }

  Serial.println("------------------------------------");
  Serial.println(" AIR MONITORING");
  Serial.println("------------------------------------");

  printSensor(
    "Air Temperature: ", t, "C", 2
  );

  printSensor(
    "Humidity: ", h, "%", 2
  );

  Serial.print("Temperature Status: ");

  if (!isfinite(t)) {

    Serial.println("SENSOR ERROR");

  } else if (t > high) {

    Serial.println("HIGH");

  } else if (t < low) {

    Serial.println("LOW");

  } else {

    Serial.println("NORMAL");
  }

  Serial.println("------------------------------------");
  Serial.println(" WATER MONITORING");
  Serial.println("------------------------------------");

  printSensor(
    "Water Temperature: ", w, "C", 2
  );

  printSensor(
    "pH ADC Voltage: ", adc, "V", 4
  );

  printSensor(
    "pH Original Voltage: ", v, "V", 4
  );

  printSensor(
    "pH Value: ", ph, "", 2
  );

  Serial.print("pH Status: ");

  if (!isfinite(ph)) {

    Serial.println("INVALID READING");

  } else if (ph < 5.5) {

    Serial.println("BELOW IDEAL RANGE");

  } else if (ph > 6.5) {

    Serial.println("ABOVE IDEAL RANGE");

  } else {

    Serial.println("IDEAL FOR LETTUCE");
  }

  Serial.println("pH Calibration: LOADED");

  Serial.print("ADS1115: ");

  Serial.println(
    adsReady ? "CONNECTED" : "ERROR"
  );

  Serial.println("------------------------------------");
  Serial.println(" COOLING FAN CONTROL");
  Serial.println("------------------------------------");

  Serial.print("Control Mode: ");

  Serial.println(
    autoMode ? "AUTOMATIC" : "MANUAL"
  );

  Serial.print("Cooling Fan: ");

  Serial.println(
    fan ? "ON" : "OFF"
  );

  printSensor(
    "Fan ON Threshold: ", high, "C", 1
  );

  printSensor(
    "Fan OFF Threshold: ", low, "C", 1
  );

  if (!autoMode && fan) {

    Serial.print("Manual Time Remaining: ");
    Serial.print(remaining / 1000);
    Serial.println(" seconds");
  }

  Serial.println("------------------------------------");
  Serial.println(" SYSTEM CONFIGURATION");
  Serial.println("------------------------------------");

  Serial.println("TDS Sensor: REMOVED");
  Serial.println("Sensor Interval: 5 seconds");
  Serial.println("Upload Interval: 15 seconds");

  Serial.print("System Uptime: ");
  Serial.print(millis() / 1000);
  Serial.println(" seconds");

  Serial.println("====================================");
}

// ==========================================
// SYSTEM SETUP
// ==========================================

void setup() {

  Serial.begin(115200);

  // START WITH FAN OFF

  digitalWrite(RELAY_PIN, RELAY_OFF);
  pinMode(RELAY_PIN, OUTPUT);

  delay(1000);

  Serial.println();
  Serial.println("====================================");
  Serial.println(" GREENPULSE SYSTEM INITIALIZING");
  Serial.println(" VERSION WITHOUT TDS SENSOR");
  Serial.println("====================================");

  setenv("TZ", "UTC0", 1);
  tzset();

  stateMutex = xSemaphoreCreateMutex();

  if (!stateMutex) {

    Serial.println("MUTEX CREATION FAILED");

    while (true) {
      delay(1000);
    }
  }

  // COMMAND ID STORAGE

  preferencesReady =
    preferences.begin("greenpulse", false);

  if (preferencesReady) {

    lastProcessedCommand =
      preferences.getLong("lastCmd", 0);
  }

  // DHT22

  dht.begin();

  Serial.println("DHT22: INITIALIZED");

  // DS18B20

  waterSensor.begin();

  Serial.print("DS18B20 devices: ");
  Serial.println(waterSensor.getDeviceCount());

  // ADS1115

  Wire.begin(SDA_PIN, SCL_PIN);
  Wire.setClock(100000);
  Wire.setTimeOut(50);

  adsReady = ads.begin(0x48);

  if (adsReady) {

    ads.setGain(GAIN_ONE);

    Serial.println("ADS1115: CONNECTED");

  } else {

    Serial.println("ADS1115: NOT DETECTED");
  }

  Serial.println("PH CALIBRATION: LOADED");
  Serial.println("TDS SENSOR: REMOVED");

  lastFanOff = millis();

  // WIFI SETUP

  WiFi.mode(WIFI_STA);
  WiFi.setAutoReconnect(false);
  WiFi.setSleep(false);

  // START SAFETY TASK

  BaseType_t safetyOK =
    xTaskCreatePinnedToCore(
      safetyTask,
      "FanSafety",
      4096,
      NULL,
      3,
      NULL,
      1
    );

  if (safetyOK != pdPASS) {

    digitalWrite(RELAY_PIN, RELAY_OFF);

    Serial.println("SAFETY TASK FAILED");

    while (true) {
      delay(1000);
    }
  }

  delay(2000);

  readSensors();

  lastSensorRead = millis();

  // START NETWORK TASK

  BaseType_t networkOK =
    xTaskCreatePinnedToCore(
      networkTask,
      "GreenPulseNetwork",
      12288,
      NULL,
      1,
      NULL,
      0
    );

  if (networkOK != pdPASS) {

    Serial.println("NETWORK TASK FAILED");

    while (true) {
      delay(1000);
    }
  }

  Serial.println("GREENPULSE SYSTEM READY");

  displayStatus();
}

// ==========================================
// MAIN LOOP
// ==========================================

void loop() {

  if (millis() - lastSensorRead >=
      SENSOR_INTERVAL) {

    lastSensorRead = millis();

    readSensors();

    displayStatus();
  }

  delay(20);
}
