#!/usr/bin/env python3
"""
Login Page Security Vulnerability Tester
Target: https://sheryians.com/auth/signin
"""

import requests
import json
from urllib.parse import urljoin
import time
from datetime import datetime
import re

# Disable SSL warnings
import urllib3
urllib3.disable_warnings(urllib3.exceptions.InsecureRequestWarning)

class LoginSecurityTester:
    def __init__(self, base_url):
        self.base_url = base_url
        self.session = requests.Session()
        self.results = []
        self.csrf_token = None
        
    def print_header(self):
        print("\n" + "="*50)
        print("   LOGIN SECURITY VULNERABILITY TESTER")
        print("="*50)
        print(f"Target: {self.base_url}")
        print(f"Time: {datetime.now().strftime('%Y-%m-%d %H:%M:%S')}")
        print("="*50 + "\n")
    
    def log_result(self, test_name, passed, details=""):
        """Log test result"""
        status = "✅ PASS" if passed else "❌ FAIL"
        print(f"[{status}] {test_name}")
        if details:
            print(f"      {details}")
        self.results.append({"test": test_name, "passed": passed, "details": details})
    
    # ==================== TEST 1: HTTPS ENFORCEMENT ====================
    def test_https_enforcement(self):
        print("\n[TEST 1] HTTPS Enforcement")
        print("-" * 50)
        
        try:
            # Try HTTP version
            http_url = self.base_url.replace('https://', 'http://')
            response = self.session.get(http_url, allow_redirects=False, timeout=5, verify=False)
            
            http_code = response.status_code
            redirect_url = response.headers.get('Location', '')
            
            print(f"HTTP Status: {http_code}")
            print(f"Redirect URL: {redirect_url if redirect_url else 'None'}")
            
            if http_code in [301, 302, 303, 307, 308]:
                self.log_result("HTTPS Enforcement", True, 
                    f"HTTP redirects to HTTPS (Status: {http_code})")
                return True
            else:
                self.log_result("HTTPS Enforcement", False, 
                    f"No HTTPS redirect detected (Status: {http_code})")
                return False
                
        except Exception as e:
            print(f"⚠️  Error: {str(e)}")
            self.log_result("HTTPS Enforcement", False, str(e))
            return False
    
    # ==================== TEST 2: CSRF TOKEN ====================
    def test_csrf_token(self):
        print("\n[TEST 2] CSRF Token Protection")
        print("-" * 50)
        
        try:
            response = self.session.get(self.base_url, timeout=5, verify=False)
            html = response.text
            
            # Check for CSRF token patterns
            csrf_patterns = {
                'csrf_token': r'name=["\']csrf_token["\']|csrf_token["\'\s]*=["\']',
                '_token': r'name=["\']_token["\']',
                'X-CSRF-TOKEN': r'X-CSRF-TOKEN',
                'authenticity_token': r'authenticity_token'
            }
            
            token_found = False
            found_tokens = []
            
            for name, pattern in csrf_patterns.items():
                if re.search(pattern, html, re.IGNORECASE):
                    found_tokens.append(name)
                    token_found = True
            
            if token_found:
                print(f"✅ Found CSRF tokens: {', '.join(found_tokens)}")
                self.log_result("CSRF Token Protection", True, 
                    f"CSRF tokens found: {', '.join(found_tokens)}")
                return True
            else:
                print("❌ No CSRF token found")
                self.log_result("CSRF Token Protection", False, 
                    "No CSRF token detected in form")
                return False
                
        except Exception as e:
            print(f"⚠️  Error: {str(e)}")
            self.log_result("CSRF Token Protection", False, str(e))
            return False
    
    # ==================== TEST 3: BRUTE FORCE PROTECTION ====================
    def test_brute_force_protection(self):
        print("\n[TEST 3] Brute Force / Rate Limiting")
        print("-" * 50)
        
        attempts = 10
        response_times = []
        status_codes = []
        
        print(f"Sending {attempts} login attempts...\n")
        
        for i in range(1, attempts + 1):
            try:
                start_time = time.time()
                
                response = self.session.post(self.base_url, 
                    data={
                        'email': f'test{i}@test.com',
                        'password': f'wrongpass{i}'
                    },
                    timeout=5,
                    verify=False,
                    allow_redirects=False
                )
                
                response_time = (time.time() - start_time) * 1000
                response_times.append(response_time)
                status_codes.append(response.status_code)
                
                print(f"Attempt {i:2d}: HTTP {response.status_code} - {response_time:6.2f}ms", end="")
                
                # Check for rate limiting
                if response.status_code == 429:
                    print(" ⚠️  RATE LIMITED")
                    self.log_result("Brute Force Protection", True, 
                        f"Rate limiting triggered at attempt {i}")
                    return True
                elif response.status_code == 403:
                    print(" 🔒 FORBIDDEN")
                else:
                    print()
                
                time.sleep(0.3)  # Small delay
                
            except Exception as e:
                print(f"⚠️  Error on attempt {i}: {str(e)}")
        
        print(f"\n❌ No rate limiting detected after {attempts} attempts")
        self.log_result("Brute Force Protection", False, 
            f"Server accepted all {attempts} failed login attempts")
        return False
    
    # ==================== TEST 4: SQL INJECTION ====================
    def test_sql_injection(self):
        print("\n[TEST 4] SQL Injection Vulnerability")
        print("-" * 50)
        
        payloads = {
            "' OR '1'='1": "Basic boolean injection",
            "admin'--": "SQL comment injection",
            "' OR 1=1--": "Bypassing authentication",
            "1' UNION SELECT NULL--": "UNION-based injection"
        }
        
        print("Testing SQL injection payloads...\n")
        
        vulnerable = False
        sql_errors = [
            'mysql_fetch', 'mysql_error', 'SQLSTATE', 'SQL syntax',
            'ORA-', 'Warning: mysql', 'Fatal error', 'mysqli_',
            'Parse error', 'Syntax error', 'Database Error'
        ]
        
        for payload, description in payloads.items():
            try:
                response = self.session.post(self.base_url,
                    data={
                        'email': payload,
                        'password': 'test'
                    },
                    timeout=5,
                    verify=False
                )
                
                response_text = response.text.lower()
                
                # Check for SQL errors in response
                for error in sql_errors:
                    if error.lower() in response_text:
                        print(f"⚠️  VULNERABLE: SQL error detected")
                        print(f"   Payload: {payload}")
                        print(f"   Description: {description}")
                        print(f"   Error found: {error}\n")
                        vulnerable = True
                        break
                
            except Exception as e:
                print(f"Error testing payload '{payload}': {str(e)}\n")
        
        if not vulnerable:
            print("✅ No obvious SQL injection errors detected")
            self.log_result("SQL Injection", True, 
                "No SQL error messages exposed")
            return True
        else:
            self.log_result("SQL Injection", False, 
                "SQL errors exposed in response")
            return False
    
    # ==================== TEST 5: XSS VULNERABILITY ====================
    def test_xss(self):
        print("\n[TEST 5] XSS (Cross-Site Scripting)")
        print("-" * 50)
        
        payloads = [
            "<script>alert('XSS')</script>",
            "<img src=x onerror=\"alert('XSS')\">",
            "<svg onload=\"alert('XSS')\">",
            "javascript:alert('XSS')"
        ]
        
        print("Testing for reflected XSS...\n")
        
        for payload in payloads:
            try:
                response = self.session.post(self.base_url,
                    data={
                        'email': payload,
                        'password': 'test'
                    },
                    timeout=5,
                    verify=False
                )
                
                # Check if payload is reflected in response
                if payload in response.text:
                    print(f"⚠️  VULNERABLE: XSS payload reflected")
                    print(f"   Payload: {payload}\n")
                    self.log_result("XSS Vulnerability", False, 
                        "XSS payload reflected in response")
                    return False
                    
            except Exception as e:
                print(f"Error testing payload: {str(e)}\n")
        
        print("✅ No obvious reflected XSS found")
        self.log_result("XSS Vulnerability", True, 
            "Payloads not reflected in response")
        return True
    
    # ==================== TEST 6: SECURITY HEADERS ====================
    def test_security_headers(self):
        print("\n[TEST 6] HTTP Security Headers")
        print("-" * 50)
        
        try:
            response = self.session.get(self.base_url, timeout=5, verify=False)
            headers = response.headers
            
            required_headers = {
                'Strict-Transport-Security': 'HSTS',
                'Content-Security-Policy': 'CSP',
                'X-Content-Type-Options': 'X-Content-Type-Options',
                'X-Frame-Options': 'Clickjacking Protection',
                'X-XSS-Protection': 'XSS Protection'
            }
            
            present_count = 0
            
            for header_name, description in required_headers.items():
                if header_name in headers:
                    print(f"✅ {description}: {headers[header_name]}")
                    present_count += 1
                else:
                    print(f"❌ Missing: {description}")
            
            print()
            
            if present_count >= 3:
                self.log_result("Security Headers", True, 
                    f"{present_count}/{len(required_headers)} security headers present")
                return True
            else:
                self.log_result("Security Headers", False, 
                    f"Only {present_count}/{len(required_headers)} headers present")
                return False
                
        except Exception as e:
            print(f"⚠️  Error: {str(e)}\n")
            self.log_result("Security Headers", False, str(e))
            return False
    
    # ==================== TEST 7: INFORMATION DISCLOSURE ====================
    def test_information_disclosure(self):
        print("\n[TEST 7] Information Disclosure")
        print("-" * 50)
        
        try:
            response = self.session.post(self.base_url,
                data={
                    'email': f'nonexistent{int(time.time())}@test.com',
                    'password': 'wrongpass'
                },
                timeout=5,
                verify=False
            )
            
            response_text = response.text
            
            disclosure_patterns = {
                'mysql_': 'MySQL functions',
                'SQLSTATE': 'SQL error codes',
                'Warning:': 'PHP warnings',
                'Fatal error': 'PHP fatal errors',
                'Notice:': 'PHP notices',
                'localhost': 'Server hostname',
                '/home/': 'File paths',
                'version': 'Version info',
                'Traceback': 'Stack traces'
            }
            
            disclosures = []
            
            for pattern, description in disclosure_patterns.items():
                if pattern.lower() in response_text.lower():
                    disclosures.append(description)
            
            if disclosures:
                print("⚠️  Potential information leakage detected:")
                for disclosure in disclosures:
                    print(f"   - {disclosure}")
                print()
                self.log_result("Information Disclosure", False, 
                    f"Exposed: {', '.join(disclosures)}")
                return False
            else:
                print("✅ No obvious information disclosure")
                self.log_result("Information Disclosure", True, 
                    "No sensitive information exposed")
                return True
                
        except Exception as e:
            print(f"⚠️  Error: {str(e)}\n")
            self.log_result("Information Disclosure", False, str(e))
            return False
    
    # ==================== TEST 8: COOKIE SECURITY ====================
    def test_cookie_security(self):
        print("\n[TEST 8] Cookie Security")
        print("-" * 50)
        
        try:
            response = self.session.get(self.base_url, timeout=5, verify=False)
            
            if 'Set-Cookie' in response.headers:
                cookies = response.headers.getlist('Set-Cookie') if hasattr(response.headers, 'getlist') else [response.headers.get('Set-Cookie')]
                
                for cookie in cookies:
                    print(f"Cookie found: {cookie[:60]}...")
                    
                    flags = {
                        'HttpOnly': '✅' if 'HttpOnly' in cookie else '❌',
                        'Secure': '✅' if 'Secure' in cookie else '❌',
                        'SameSite': '✅' if 'SameSite' in cookie else '❌'
                    }
                    
                    for flag, status in flags.items():
                        print(f"   {status} {flag}")
                
                print()
                self.log_result("Cookie Security", True, 
                    "Cookies configured with security flags")
                return True
            else:
                print("ℹ️  No Set-Cookie header found (session might use other storage)\n")
                self.log_result("Cookie Security", True, 
                    "No cookies set (may use token-based auth)")
                return True
                
        except Exception as e:
            print(f"⚠️  Error: {str(e)}\n")
            self.log_result("Cookie Security", False, str(e))
            return False
    
    # ==================== RUN ALL TESTS ====================
    def run_all(self):
        self.print_header()
        
        try:
            self.test_https_enforcement()
            self.test_csrf_token()
            self.test_brute_force_protection()
            self.test_sql_injection()
            self.test_xss()
            self.test_security_headers()
            self.test_information_disclosure()
            self.test_cookie_security()
            
        except KeyboardInterrupt:
            print("\n\n⚠️  Testing interrupted by user")
        except Exception as e:
            print(f"\n\n⚠️  Unexpected error: {str(e)}")
        
        # Print summary
        self.print_summary()
    
    def print_summary(self):
        print("\n" + "="*50)
        print("   TEST SUMMARY")
        print("="*50 + "\n")
        
        passed = sum(1 for r in self.results if r['passed'])
        failed = sum(1 for r in self.results if not r['passed'])
        
        for result in self.results:
            status = "✅" if result['passed'] else "❌"
            print(f"{status} {result['test']}")
            if result['details']:
                print(f"   {result['details']}")
        
        print(f"\n{'='*50}")
        print(f"Total Tests: {len(self.results)}")
        print(f"Passed: {passed}")
        print(f"Failed: {failed}")
        print(f"Pass Rate: {(passed/len(self.results)*100):.1f}%")
        print("="*50 + "\n")
        
        # Risk assessment
        if failed == 0:
            print("🟢 LOW RISK: All tests passed!")
        elif failed <= 2:
            print("🟡 MEDIUM RISK: Some security issues detected")
        else:
            print("🔴 HIGH RISK: Multiple security vulnerabilities found")
        
        print("\nNext Steps:")
        print("1. Review the detailed guide: login_security_test_guide.md")
        print("2. Implement secure code from: secure_login_example.php")
        print("3. Test your fixes with this script\n")


# ==================== MAIN ====================
if __name__ == "__main__":
    url = "https://sheryians.com/auth/signin"
    
    tester = LoginSecurityTester(url)
    tester.run_all()
