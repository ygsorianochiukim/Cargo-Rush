export interface Credentials {
  email: string;
  password: string;
}

export interface Me {
  portal_access?: { shareholders: boolean; marketing: boolean; cash_flow_account_link?: boolean };
  name: string;
  email: string;
  role_label: string;
  company_name: string | null;
  permissions: string[];
}
