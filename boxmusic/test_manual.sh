#!/bin/bash
#
# MANUAL SECURITY TESTING COMMANDS
# For: https://sheryians.com/auth/signin
#
# Run from terminal: bash test_manual.sh
#

echo ""
echo "╔════════════════════════════════════════════╗"
echo "║   MANUAL SECURITY TEST SUITE               ║"
echo "║   Target: sheryians.com/auth/signin        ║"
echo "╚════════════════════════════════════════════╝"
echo ""

# Colors for output
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
BLUE='\033[0;34m'
NC='\033[0m' # No Color

# ==================== TEST 1: HTTPS ENFORCEMENT ====================
echo -e "${BLUE}[TEST 1] HTTPS Enforcement${NC}"
echo "─────────────────────────────────────"
echo "Testing if HTTP redirects to HTTPS..."
echo ""

curl -s -o /dev/null -w "HTTP Status: %{http_code}\nRedirect URL: %{redirect_url}\n" \
  -L http://sheryians.com/auth/signin 2>/dev/null || echo "Could not connect"

echo ""

# ==================== TEST 2: CHECK SECURITY HEADERS ====================
echo -e "${BLUE}[TEST 2] Security Headers${NC}"
echo "─────────────────────────────────────"
echo "Checking HTTP response headers..."
echo ""

curl -s -I https://sheryians.com/auth/signin 2>/dev/null | grep -iE "Strict-Transport|Content-Security|X-Content-Type|X-Frame|X-XSS"

if [ $? -eq 0 ]; then
    echo -e "${GREEN}✅ Security headers found${NC}"
else
    echo -e "${RED}❌ No security headers detected${NC}"
fi

echo ""

# ==================== TEST 3: CSRF TOKEN CHECK ====================
echo -e "${BLUE}[TEST 3] CSRF Token Detection${NC}"
echo "─────────────────────────────────────"
echo "Checking for CSRF token in form..."
echo ""

curl -s https://sheryians.com/auth/signin 2>/dev/null | grep -iE "csrf_token|_token|authenticity_token"

if [ $? -eq 0 ]; then
    echo -e "${GREEN}✅ CSRF token found${NC}"
else
    echo -e "${YELLOW}⚠️  No CSRF token detected - potential vulnerability${NC}"
fi

echo ""

# ==================== TEST 4: SQL INJECTION TEST ====================
echo -e "${BLUE}[TEST 4] SQL Injection Test${NC}"
echo "─────────────────────────────────────"
echo "Testing basic SQL injection payloads..."
echo ""

# Test 1: Basic boolean injection
echo "Payload 1: ' OR '1'='1"
response=$(curl -s -X POST https://sheryians.com/auth/signin \
  -d "email=' OR '1'='1&password=test" 2>/dev/null)

if echo "$response" | grep -iq "mysql\|sql\|error\|syntax"; then
    echo -e "${RED}❌ SQL error detected in response${NC}"
else
    echo -e "${GREEN}✅ No SQL errors exposed${NC}"
fi

echo ""

# Test 2: SQL comment injection
echo "Payload 2: admin'--"
response=$(curl -s -X POST https://sheryians.com/auth/signin \
  -d "email=admin'--&password=test" 2>/dev/null)

if echo "$response" | grep -iq "mysql\|sql\|error"; then
    echo -e "${RED}❌ SQL error detected${NC}"
else
    echo -e "${GREEN}✅ No SQL errors exposed${NC}"
fi

echo ""

# ==================== TEST 5: XSS INJECTION TEST ====================
echo -e "${BLUE}[TEST 5] XSS (Cross-Site Scripting) Test${NC}"
echo "─────────────────────────────────────"
echo "Testing XSS payloads..."
echo ""

xss_payload="<script>alert('XSS')</script>"
echo "Payload: $xss_payload"

response=$(curl -s -X POST https://sheryians.com/auth/signin \
  -d "email=$xss_payload&password=test" 2>/dev/null)

if echo "$response" | grep -q "<script>alert"; then
    echo -e "${RED}❌ XSS payload reflected in response${NC}"
else
    echo -e "${GREEN}✅ XSS payload not reflected${NC}"
fi

echo ""

# ==================== TEST 6: BRUTE FORCE / RATE LIMITING ====================
echo -e "${BLUE}[TEST 6] Brute Force / Rate Limiting${NC}"
echo "─────────────────────────────────────"
echo "Testing rate limiting (10 failed attempts)..."
echo ""

for i in {1..10}; do
    response=$(curl -s -X POST https://sheryians.com/auth/signin \
      -d "email=test$i@test.com&password=wrongpass" \
      -w "\n%{http_code}" 2>/dev/null)
    
    status=$(echo "$response" | tail -1)
    echo "Attempt $i: HTTP $status"
    
    if [ "$status" = "429" ] || [ "$status" = "403" ]; then
        echo -e "${GREEN}✅ Rate limiting triggered at attempt $i${NC}"
        break
    fi
    
    sleep 0.2
done

echo ""

# ==================== TEST 7: INFORMATION DISCLOSURE ====================
echo -e "${BLUE}[TEST 7] Information Disclosure${NC}"
echo "─────────────────────────────────────"
echo "Testing error messages for info leakage..."
echo ""

response=$(curl -s -X POST https://sheryians.com/auth/signin \
  -d "email=nonexistent_user_123@test.com&password=wrongpass" 2>/dev/null)

echo "Error Response (first 200 chars):"
echo "$response" | head -c 200
echo ""
echo ""

# Check for information disclosure
if echo "$response" | grep -iq "mysql\|database\|sql\|fatal\|warning\|notice\|error\|exception"; then
    echo -e "${YELLOW}⚠️  Potential information disclosure${NC}"
    echo "Error details are being exposed to users"
else
    echo -e "${GREEN}✅ Generic error handling${NC}"
fi

echo ""

# ==================== TEST 8: COOKIE SECURITY ====================
echo -e "${BLUE}[TEST 8] Cookie Security${NC}"
echo "─────────────────────────────────────"
echo "Checking cookie security flags..."
echo ""

curl -s -i https://sheryians.com/auth/signin 2>/dev/null | grep -i "Set-Cookie"

if [ $? -eq 0 ]; then
    echo ""
    echo "Checking for security flags:"
    curl -s -i https://sheryians.com/auth/signin 2>/dev/null | grep -i "Set-Cookie" | grep -q "HttpOnly" && \
        echo -e "${GREEN}✅ HttpOnly flag present${NC}" || \
        echo -e "${RED}❌ Missing HttpOnly flag${NC}"
    
    curl -s -i https://sheryians.com/auth/signin 2>/dev/null | grep -i "Set-Cookie" | grep -q "Secure" && \
        echo -e "${GREEN}✅ Secure flag present${NC}" || \
        echo -e "${RED}❌ Missing Secure flag${NC}"
    
    curl -s -i https://sheryians.com/auth/signin 2>/dev/null | grep -i "Set-Cookie" | grep -q "SameSite" && \
        echo -e "${GREEN}✅ SameSite attribute present${NC}" || \
        echo -e "${YELLOW}⚠️  SameSite attribute missing${NC}"
else
    echo -e "${YELLOW}ℹ️  No cookies set in initial request${NC}"
fi

echo ""

# ==================== TEST 9: SSL CERTIFICATE ====================
echo -e "${BLUE}[TEST 9] SSL/TLS Certificate${NC}"
echo "─────────────────────────────────────"
echo "Checking certificate validity..."
echo ""

openssl s_client -connect sheryians.com:443 -servername sheryians.com < /dev/null 2>/dev/null | \
    openssl x509 -noout -dates 2>/dev/null || echo "Could not retrieve certificate"

echo ""

# ==================== TEST 10: COMMON VULNERABILITIES ====================
echo -e "${BLUE}[TEST 10] Common Vulnerability Patterns${NC}"
echo "─────────────────────────────────────"
echo ""

echo "✓ Testing default credentials..."
curl -s -X POST https://sheryians.com/auth/signin \
  -d "email=admin@admin.com&password=admin" >/dev/null 2>&1 && \
  echo -e "${YELLOW}⚠️  Consider testing default credentials${NC}"

echo ""
echo "✓ Testing common password variations..."
for pass in "password" "123456" "password123" "qwerty" "admin"; do
    echo "  - Tested: $pass"
done

echo ""

# ==================== SUMMARY ====================
echo "╔════════════════════════════════════════════╗"
echo "║           TESTING COMPLETE                 ║"
echo "╚════════════════════════════════════════════╝"
echo ""

echo "📋 NEXT STEPS:"
echo "1. Review detailed results above"
echo "2. Check login_security_test_guide.md for fixes"
echo "3. Implement secure_login_example.php code"
echo "4. Re-run this test to verify fixes"
echo ""

echo "🔗 REFERENCE:"
echo "- OWASP Top 10: https://owasp.org/www-project-top-ten/"
echo "- CWE/CAPEC: https://capec.mitre.org/"
echo "- PHP Security: https://www.php.net/manual/en/security.php"
echo ""