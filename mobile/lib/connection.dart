const defaultApi = String.fromEnvironment('REPAIRPRO_API');
const localCaDer = String.fromEnvironment('REPAIRPRO_CA_DER');

/// Accept a bare laptop IPv4 address in a configured LAN build.
String expandLaptopAddress(String input) {
  final value = input.trim();
  final base = Uri.tryParse(defaultApi);
  if (base == null || base.scheme != 'https' || base.host.isEmpty) return value;
  final parts = value.split('.');
  if (parts.length != 4 ||
      parts.any(
          (p) => !RegExp(r'^[0-9]{1,3}$').hasMatch(p) || int.parse(p) > 255)) {
    return value;
  }
  return base.replace(host: value).toString();
}
